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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

/*
 * LHDN keeps an invalid document, so an invoice that is corrected and sent again has two accepted attempts. Only the
 * newest one counts.
 */

const SECOND_API = 'https://api.myinvois.test/api/v1.0';

beforeEach(function () {
    $this->travelTo('2026-12-27 02:00:00');
    Http::preventStrayRequests();
    config(['auth.guards.web.driver' => DevelopmentActor::DRIVER]);
    $this->company = Company::factory()->create(COMPANY_DETAILS);
    $this->user = User::factory()->create(['email' => DevelopmentActor::EMAIL]);
    $this->user->companies()->attach($this->company, ['role' => CompanyRole::Owner]);
    $this->invoice = issuedIn($this->company);
    $this->url = "/api/companies/{$this->company->id}/invoices/{$this->invoice->id}";
    currentCompany()->runFor($this->company, fn () => MyInvoisConnection::factory()->create());
    Queue::fake();

    $this->attempt = function (array $values, ?SalesDocument $invoice = null): MyInvoisSubmission {
        return currentCompany()->runFor($this->company, function () use ($values, $invoice): MyInvoisSubmission {
            $submission = (new MyInvoisSubmission)->forceFill([
                'sales_document_id' => ($invoice ?? $this->invoice)->id, 'status' => 'pending', 'issued_at' => now(), ...$values,
            ]);
            $submission->save();

            return $submission;
        });
    };
    $this->accepted = fn (int $number, array $values = [], ?SalesDocument $invoice = null): MyInvoisSubmission => ($this->attempt)([
        'status' => 'accepted', 'submission_uid' => "SUBMISSION{$number}", 'document_uuid' => "DOCUMENT{$number}", 'answered_at' => now(), ...$values,
    ], $invoice);
    $this->setStatus = fn (string $status, array $changes = []) => DB::table('sales_documents')
        ->where('id', $this->invoice->id)->update(['status' => $status, ...$changes]);
    $this->status = fn (): string => DB::table('sales_documents')->where('id', $this->invoice->id)->value('status');
    $this->row = fn (MyInvoisSubmission $submission): stdClass => DB::table('myinvois_submissions')->where('id', $submission->id)->sole();
    $this->result = fn (int $number, string $status, array $more = []) => Http::response([
        'documentSummary' => [['uuid' => "DOCUMENT{$number}", 'status' => $status, 'longId' => "LONG{$number}", ...$more]],
    ]);
    $this->fake = fn (array $answers) => Http::fake([
        '*/connect/token' => Http::response(['access_token' => 'the-token', 'expires_in' => 3600]), ...$answers,
    ]);
    $this->check = fn () => app()->call([(new FetchValidationResult($this->company->id, $this->invoice->id))->withFakeQueueInteractions(), 'handle']);
    $this->send = function (int $attempt = 1): SubmitInvoice {
        $job = (new SubmitInvoice($this->company->id, $this->invoice->id))->withFakeQueueInteractions();
        $job->job->attempts = $attempt;
        app()->call([$job, 'handle']);

        return $job;
    };
});

test('asks LHDN about the newest document, and keeps the result of the older one', function () {
    $first = ($this->accepted)(1, ['errors' => [['code' => 'CV317', 'message' => 'Wrong state']]]);
    $second = ($this->accepted)(2);
    ($this->setStatus)('submitted');
    $before = ($this->row)($first);
    ($this->fake)([SECOND_API.'/documentsubmissions/SUBMISSION2*' => ($this->result)(2, 'Valid')]);

    ($this->check)();

    expect(($this->status)())->toBe('valid')
        ->and(($this->row)($second)->long_id)->toBe('LONG2')
        ->and(($this->row)($first))->toEqual($before);
    $this->getJson($this->url)->assertOk()->assertJsonPath('data.lhdn.uuid', 'DOCUMENT2')
        ->assertJsonPath('data.lhdn.validation_link', 'https://portal.myinvois.test/DOCUMENT2/share/LONG2');
});

test('a slow answer about the older document changes nothing', function (string $status, array $more) {
    $first = ($this->accepted)(1);
    ($this->setStatus)('submitted');
    $second = null;
    ($this->fake)([SECOND_API.'/documentsubmissions/SUBMISSION1*' => function () use (&$second, $status, $more) {
        // Meanwhile the invoice was found invalid, corrected and sent again.
        $second = ($this->accepted)(2);

        return $status === 'Down' ? Http::response('', 503) : ($this->result)(1, $status, $more);
    }, SECOND_API.'/documents/DOCUMENT1/details' => Http::response(['uuid' => 'DOCUMENT1', 'status' => 'Invalid'])]);
    $before = ($this->row)($first);

    ($this->check)();

    expect(($this->status)())->toBe('submitted')
        ->and(($this->row)($first))->toEqual($before)
        ->and(($this->row)($second))->toMatchObject(['validated_at' => null, 'errors' => null, 'problem' => null, 'retry_at' => null]);
    $this->assertDatabaseMissing('audit_logs', ['subject_id' => $this->invoice->id, 'action' => strtolower($status)]);
})->with([
    'invalid' => ['Invalid', []],
    'valid' => ['Valid', []],
    'cancelled' => ['Cancelled', ['cancelDateTime' => '2026-12-27T01:00:00Z']],
    'not done' => ['Submitted', []],
    'no answer' => ['Down', []],
]);

test('cancels the newest document at LHDN', function () {
    ($this->accepted)(1);
    ($this->accepted)(2, ['validated_at' => now(), 'long_id' => 'LONG2']);
    ($this->setStatus)('valid');
    ($this->fake)([SECOND_API.'/documents/state/DOCUMENT2/state' => Http::response(['uuid' => 'DOCUMENT2', 'status' => 'Cancelled'])]);

    $this->postJson("{$this->url}/cancel", ['reason' => 'Wrong buyer'])->assertOk()->assertJsonPath('data.status', 'cancelled');
});

test('what LHDN accepted before does not count while a newer attempt is open or was refused', function (string $status, array $attempt) {
    ($this->accepted)(1);
    ($this->attempt)($attempt);
    ($this->setStatus)($status);

    $shown = currentCompany()->runFor($this->company, fn () => $this->invoice->fresh()->acceptedSubmission());

    expect($shown)->toBeNull();
})->with([
    'waiting' => ['queued', []],
    'unclear' => ['needs_reconciliation', ['sent_at' => '2026-12-27 02:00:00']],
    'refused' => ['rejected', ['status' => 'rejected']],
]);

test('the newest document counts once LHDN accepted it', function () {
    ($this->accepted)(1);
    ($this->accepted)(2);
    ($this->setStatus)('submitted');

    $shown = currentCompany()->runFor($this->company, fn () => $this->invoice->fresh()->acceptedSubmission());

    expect($shown?->document_uuid)->toBe('DOCUMENT2');
});

test('the watchdog and the attention list look only at the newest attempt', function () {
    $moments = [null, '2026-12-27 01:50:00', '2026-12-27 01:58:00', '2026-12-27 02:30:00'];
    $number = 0;
    $values = fn (?string $problem, ?string $retryAt, int $minutesAgo): array => [
        'problem' => $problem, 'retry_at' => $retryAt, 'answered_at' => now()->subMinutes($minutesAgo),
    ];
    $expected = [];
    foreach ([[null, null, 30], ['login_refused', null, 30], ['unexpected', null, 3000], [null, '2026-12-27 02:30:00', 3000], [null, null, 3000]] as $older) {
        foreach ([null, 'login_refused', 'unavailable'] as $problem) {
            foreach ($moments as $retryAt) {
                foreach ([2, 30, 1441] as $minutesAgo) {
                    // The same newest attempt, once alone and once with an older one before it.
                    [$alone, $corrected] = [issuedIn($this->company), issuedIn($this->company)];
                    ($this->accepted)(++$number, $values(...$older), $corrected);
                    ($this->accepted)(++$number, $values($problem, $retryAt, $minutesAgo), $alone);
                    ($this->accepted)(++$number, $values($problem, $retryAt, $minutesAgo), $corrected);
                    $expected[$corrected->id] = $alone->id;
                }
            }
        }
    }
    DB::table('sales_documents')->whereIn('id', [...array_keys($expected), ...array_values($expected)])->update(['status' => 'submitted']);

    currentCompany()->runFor($this->company, function () use ($expected): void {
        foreach ([WaitingInvoices::needingAttention(...), WaitingInvoices::lost(...)] as $rule) {
            $found = SalesDocument::query()->tap($rule)->pluck('id');
            expect($found->intersect(array_values($expected)))->not->toBeEmpty();
            foreach ($expected as $corrected => $alone) {
                expect($found->contains($corrected))->toBe($found->contains($alone));
            }
        }
        $attention = SalesDocument::query()->with('submissions')->get()->filter(fn (SalesDocument $invoice): bool => WaitingInvoices::attention($invoice) !== null)->values();
        expect($attention->modelKeys())->toEqualCanonicalizing(SalesDocument::query()->tap(WaitingInvoices::needingAttention(...))->pluck('id')->all());
    });
});

test('after a lost answer it never takes the older document for the new one', function (array $found, string $status, ?string $uuid) {
    // Both within the second that the search looks at.
    ($this->accepted)(1, ['issued_at' => '2026-12-27 01:59:59']);
    ($this->attempt)(['issued_at' => '2026-12-27 02:00:00', 'sent_at' => '2026-12-27 02:00:00']);
    ($this->setStatus)('needs_reconciliation');
    ($this->fake)([SECOND_API.'/documents/search*' => Http::response(['result' => array_map(
        fn (string $id): array => ['uuid' => $id, 'submissionUid' => 'SUBMISSION', 'internalId' => 'INV-000001'], $found,
    ), 'metadata' => ['totalPages' => 1]])]);

    ($this->send)();

    $newest = DB::table('myinvois_submissions')->orderByDesc('id')->first();
    expect(($this->status)())->toBe($status)->and($newest->document_uuid)->toBe($uuid);
})->with([
    'LHDN has only the older one' => [['DOCUMENT1'], 'needs_reconciliation', null],
    'LHDN has both' => [['DOCUMENT1', 'DOCUMENT2'], 'submitted', 'DOCUMENT2'],
]);

test('a new document is dated at least two seconds after the one that LHDN has', function () {
    ($this->accepted)(1);
    $second = ($this->attempt)([]);
    ($this->setStatus)('queued');
    ($this->fake)([SECOND_API.'/documentsubmissions/' => Http::response([
        'submissionUid' => 'SUBMISSION2', 'acceptedDocuments' => [['uuid' => 'DOCUMENT2', 'invoiceCodeNumber' => 'INV-000001']],
    ], 202)]);

    ($this->send)()->assertReleased(2);
    Http::assertNothingSent();

    $this->travel(1)->seconds();
    ($this->send)(2)->assertReleased(1);

    $this->travel(1)->seconds();
    ($this->send)(3)->assertNotReleased();
    expect(($this->row)($second))->toMatchObject(['status' => 'accepted', 'issued_at' => '2026-12-27 02:00:02', 'document_uuid' => 'DOCUMENT2']);
    Http::assertSentCount(2);
    expect(Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/documentsubmissions/')))->toHaveCount(1);
});
