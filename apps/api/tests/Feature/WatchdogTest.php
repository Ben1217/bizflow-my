<?php

use App\Auth\DevelopmentActor;
use App\Enums\CompanyRole;
use App\Jobs\FetchValidationResult;
use App\Jobs\SubmitInvoice;
use App\Models\Company;
use App\Models\MyInvoisConnection;
use App\Models\MyInvoisSubmission;
use App\Models\SalesDocument;
use App\Models\User;
use App\MyInvois\WaitingInvoices;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

const WATCHDOG = 'myinvois:resume-lost-jobs';

beforeEach(function () {
    $this->travelTo('2026-12-27 02:00:00');
    Http::preventStrayRequests();
    config(['auth.guards.web.driver' => DevelopmentActor::DRIVER]);
    $this->company = Company::factory()->create(COMPANY_DETAILS);
    $user = User::factory()->create(['email' => DevelopmentActor::EMAIL]);
    $user->companies()->attach($this->company, ['role' => CompanyRole::Owner]);
    currentCompany()->runFor($this->company, fn () => MyInvoisConnection::factory()->create());
    Queue::fake();
    $this->url = "/api/companies/{$this->company->id}/invoices";

    // An invoice that was issued this many minutes ago, and whose job is lost.
    $this->queued = function (int $minutesAgo = 30, ?array $submission = null, array $changes = []): SalesDocument {
        $invoice = issuedIn($this->company);
        DB::table('sales_documents')->where('id', $invoice->id)
            ->update(['queued_at' => now()->subMinutes($minutesAgo), 'updated_at' => '2026-12-01 00:00:00', ...$changes]);
        if ($submission !== null) {
            currentCompany()->runFor($this->company, fn () => (new MyInvoisSubmission)->forceFill([
                'sales_document_id' => $invoice->id, 'status' => 'pending', 'issued_at' => now()->subMinutes($minutesAgo), ...$submission,
            ])->save());
        }
        Queue::fake();

        return $invoice;
    };
    // An invoice that LHDN accepted this many minutes ago, and that nobody asks about.
    $this->submitted = fn (int $minutesAgo = 30, array $submission = [], array $changes = []): SalesDocument => ($this->queued)(
        $minutesAgo,
        ['status' => 'accepted', 'document_uuid' => (string) str()->ulid(), 'answered_at' => now()->subMinutes($minutesAgo), ...$submission],
        ['status' => 'submitted', ...$changes],
    );
    $this->watch = fn () => $this->artisan(WATCHDOG)->assertSuccessful();
    $this->attention = fn (SalesDocument $invoice): ?string => $this->getJson("{$this->url}/{$invoice->id}")->assertOk()->json('data.lhdn.attention');
    $this->listed = fn (): array => $this->getJson("{$this->url}?status=needs_attention")->assertOk()->json('data.*.id');
});

test('T-31: a queued invoice without a job is sent once, also when the watchdog runs twice', function (?array $submission) {
    $invoice = ($this->queued)(30, $submission);

    ($this->watch)();
    ($this->watch)();
    $this->travel(5)->minutes();
    ($this->watch)();

    Queue::assertPushedTimes(SubmitInvoice::class, 1);
    Queue::assertPushed(SubmitInvoice::class, fn (SubmitInvoice $job): bool => $job->companyId === $this->company->id
        && $job->invoiceId === $invoice->id
        // A day from when it was issued, and not from now.
        && $job->retryUntil()->equalTo('2026-12-28 01:30:00'));
    Queue::assertNotPushed(FetchValidationResult::class);
    $this->assertDatabaseHas('sales_documents', [
        'id' => $invoice->id, 'status' => 'queued', 'resumed_at' => '2026-12-27 02:00:00', 'updated_at' => '2026-12-01 00:00:00',
    ]);
})->with([
    'never tried' => [null],
    'a planned try that never came' => [['problem' => 'unavailable', 'retry_at' => '2026-12-27 01:55:00']],
    'a worker that died' => [['locked_until' => '2026-12-27 01:55:00', 'sent_at' => '2026-12-27 01:53:40']],
]);

test('T-31: a submitted invoice that nobody checks is checked once', function (array $submission) {
    $invoice = ($this->submitted)(30, $submission);

    ($this->watch)();
    ($this->watch)();

    Queue::assertPushedTimes(FetchValidationResult::class, 1);
    Queue::assertPushed(FetchValidationResult::class, fn (FetchValidationResult $job): bool => $job->invoiceId === $invoice->id
        && $job->retryUntil()->equalTo('2026-12-28 01:30:00'));
    Queue::assertNotPushed(SubmitInvoice::class);
})->with([
    'never checked' => [['retry_at' => '2026-12-27 01:30:05']],
    'after the company was connected again' => [['retry_at' => null]],
    'without the reasons' => [['problem' => 'reasons_missing', 'retry_at' => '2026-12-27 01:50:00']],
]);

test('T-31: starts a job again when the new one is lost too', function () {
    ($this->queued)();
    ($this->watch)();

    $this->travel(60)->minutes();
    ($this->watch)();

    Queue::assertPushedTimes(SubmitInvoice::class, 2);
});

test('T-31: leaves an invoice alone while something is planned, busy or only just started', function (Closure $invoice) {
    $id = $invoice($this)->id;
    $row = DB::table('sales_documents')->find($id);

    ($this->watch)();

    Queue::assertNothingPushed();
    expect(DB::table('sales_documents')->find($id))->toEqual($row)
        ->and(($this->listed)())->toBe([]);
})->with([
    'issued a moment ago' => [fn ($test) => ($test->queued)(4)],
    'a planned try' => [fn ($test) => ($test->queued)(600, ['problem' => 'unavailable', 'retry_at' => '2026-12-27 03:00:00'])],
    'a try that is due now' => [fn ($test) => ($test->queued)(600, ['problem' => 'unavailable', 'retry_at' => '2026-12-27 01:58:00'])],
    'a planned try after more than a day' => [fn ($test) => ($test->queued)(1500, ['problem' => 'unavailable', 'retry_at' => '2026-12-27 02:10:00'])],
    'a busy worker' => [fn ($test) => ($test->queued)(600, ['locked_until' => '2026-12-27 02:01:00'])],
    'accepted a moment ago' => [fn ($test) => ($test->submitted)(4)],
    'a planned check' => [fn ($test) => ($test->submitted)(600, ['retry_at' => '2026-12-27 03:00:00'])],
]);

test('T-31: leaves an invoice alone that needs the user, and shows why', function (Closure $invoice, string $reason) {
    $invoice = $invoice($this);
    $row = DB::table('sales_documents')->find($invoice->id);

    ($this->watch)();

    Queue::assertNothingPushed();
    expect(DB::table('sales_documents')->find($invoice->id))->toEqual($row)
        ->and(($this->attention)($invoice))->toBe($reason)
        ->and(($this->listed)())->toBe([$invoice->id]);
    $this->getJson($this->url)->assertJsonPath('data.0.needs_attention', true);
})->with([
    'a refused login' => [fn ($test) => ($test->queued)(30, ['problem' => 'login_refused']), 'login_refused'],
    'a refused login after sending' => [fn ($test) => ($test->submitted)(30, ['problem' => 'login_refused']), 'login_refused'],
    'a mistake in the app' => [fn ($test) => ($test->queued)(30, ['problem' => 'unexpected']), 'unexpected'],
    'a mistake while asking' => [fn ($test) => ($test->submitted)(30, ['problem' => 'unexpected']), 'unexpected'],
    'reconciliation' => [fn ($test) => ($test->queued)(30, ['sent_at' => '2026-12-27 01:30:00', 'problem' => 'unavailable'], ['status' => 'needs_reconciliation']), 'reconciliation'],
    'reconciliation with a planned search' => [fn ($test) => ($test->queued)(30, ['sent_at' => '2026-12-27 01:30:00', 'retry_at' => '2026-12-27 03:00:00'], ['status' => 'needs_reconciliation']), 'reconciliation'],
    'a day without LHDN' => [fn ($test) => ($test->queued)(1440, ['problem' => 'unavailable']), 'timed_out'],
    'a day in the queue' => [fn ($test) => ($test->queued)(1440), 'timed_out'],
    'a day without a result' => [fn ($test) => ($test->submitted)(1440), 'timed_out'],
    'issued before there was a watchdog' => [fn ($test) => ($test->queued)(30, null, ['queued_at' => null]), 'timed_out'],
]);

test('T-31: a company without a connection is left alone', function () {
    ($this->queued)();
    ($this->submitted)();
    currentCompany()->runFor($this->company, fn () => MyInvoisConnection::query()->delete());

    ($this->watch)();

    Queue::assertNothingPushed();
});

test('an invoice that is done or a draft needs no attention', function (string $status) {
    $invoice = ($this->submitted)(3000, changes: ['status' => $status]);

    ($this->watch)();

    Queue::assertNothingPushed();
    expect(($this->attention)($invoice))->toBeNull()->and(($this->listed)())->toBe([]);
    $this->getJson($this->url)->assertJsonPath('data.0.needs_attention', false);
})->with(['valid', 'invalid', 'rejected']);

test('the lost jobs of every company are started again', function () {
    $other = Company::factory()->create(COMPANY_DETAILS);
    currentCompany()->runFor($other, fn () => MyInvoisConnection::factory()->create());
    ($this->queued)();
    $foreign = issuedIn($other);
    DB::table('sales_documents')->update(['queued_at' => now()->subHour()]);
    Queue::fake();

    ($this->watch)();

    expect(Queue::pushed(SubmitInvoice::class)->pluck('companyId')->sort()->values()->all())
        ->toBe(collect([$this->company->id, $other->id])->sort()->values()->all())
        ->and(Queue::pushed(SubmitInvoice::class)->pluck('invoiceId'))->toContain($foreign->id);
});

test('when the queue cannot be reached, the next run tries again', function () {
    $invoice = ($this->queued)();
    $working = Queue::getFacadeRoot();
    Queue::shouldReceive('connection')->andThrow(new RuntimeException('Connection refused'));

    expect(fn () => $this->artisan(WATCHDOG)->run())->toThrow(RuntimeException::class);
    $this->assertDatabaseHas('sales_documents', ['id' => $invoice->id, 'resumed_at' => null]);

    Queue::swap($working);
    ($this->watch)();
    Queue::assertPushedTimes(SubmitInvoice::class, 1);
});

test('sending by hand starts a new day, and takes the old reason away', function () {
    $invoice = ($this->queued)(3000, ['problem' => 'login_refused'], ['resumed_at' => '2026-12-27 01:59:00']);

    $this->postJson("{$this->url}/{$invoice->id}/send")->assertOk()->assertJsonPath('data.lhdn.attention', null);

    Queue::assertPushedTimes(SubmitInvoice::class, 1);
    $this->assertDatabaseHas('sales_documents', ['id' => $invoice->id, 'queued_at' => '2026-12-27 02:00:00', 'resumed_at' => null]);

    // That job is lost as well.
    $this->travel(10)->minutes();
    ($this->watch)();
    Queue::assertPushedTimes(SubmitInvoice::class, 2);
});

test('a job that was queued before the watchdog existed still runs for a day', function (string $class) {
    $job = new $class($this->company->id, 'invoice-1');
    // How PHP wrote it before the deadline was added.
    $data = $job->__serialize();
    unset($data['deadline']);
    $old = (new ReflectionClass($class))->newInstanceWithoutConstructor();
    $old->__unserialize($data);

    expect($old->invoiceId)->toBe('invoice-1')->and($old->retryUntil()->equalTo(now()->addDay()))->toBeTrue();
})->with([SubmitInvoice::class, FetchValidationResult::class]);

test('the rule for one invoice and the one for the list always agree', function () {
    $moments = [null, '2026-12-27 01:50:00', '2026-12-27 01:58:00', '2026-12-27 02:30:00'];
    foreach (['pending' => 'queued', 'accepted' => 'submitted'] as $status => $invoiceStatus) {
        foreach ([null, 'login_refused', 'unavailable', 'unexpected', 'reasons_missing'] as $problem) {
            foreach ($moments as $retryAt) {
                foreach ([[30, null], [1439, null], [1441, null], [1441, '2026-12-27 02:01:00'], [1441, '2026-12-27 01:59:00']] as [$minutesAgo, $lockedUntil]) {
                    ($this->queued)($minutesAgo, [
                        'status' => $status, 'problem' => $problem, 'retry_at' => $retryAt, 'answered_at' => now()->subMinutes($minutesAgo),
                        'locked_until' => $lockedUntil, 'document_uuid' => $status === 'accepted' ? (string) str()->ulid() : null,
                    ], ['status' => $invoiceStatus]);
                }
            }
        }
    }

    currentCompany()->runFor($this->company, function (): void {
        $all = SalesDocument::query()->with('submissions')->get();
        $byRule = $all->filter(fn (SalesDocument $invoice): bool => WaitingInvoices::attention($invoice) !== null)->values()->modelKeys();
        $byQuery = SalesDocument::query()->tap(WaitingInvoices::needingAttention(...))->get()->modelKeys();
        $lost = SalesDocument::query()->tap(WaitingInvoices::lost(...))->get()->modelKeys();

        expect($all)->toHaveCount(200)
            ->and($byRule)->toEqualCanonicalizing($byQuery)->not->toBe([])
            ->and($lost)->not->toBe([])
            // The app and the user never both have to act.
            ->and(array_intersect($lost, $byQuery))->toBe([]);
    });
});

test('T-24: the attention tab never shows invoices of another company', function () {
    $foreign = Company::factory()->create(COMPANY_DETAILS);
    issuedIn($foreign);
    DB::table('sales_documents')->update(['queued_at' => null]);

    expect(($this->listed)())->toBe([]);
});

test('the watchdog runs every five minutes', function () {
    $scheduled = collect(app(Schedule::class)->events())->first(fn ($event): bool => str_contains((string) $event->command, WATCHDOG));

    expect($scheduled?->expression)->toBe('*/5 * * * *');
});
