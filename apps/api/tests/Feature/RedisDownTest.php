<?php

use App\Auth\DevelopmentActor;
use App\Enums\CompanyRole;
use App\Jobs\FetchValidationResult;
use App\Jobs\SubmitInvoice;
use App\Models\Company;
use App\Models\Customer;
use App\Models\MyInvoisConnection;
use App\Models\MyInvoisSubmission;
use App\Models\SalesDocument;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

const QUEUE_DOWN = 'The app cannot send this invoice right now. It is saved and waiting, and the app tries again by itself, normally within 10 minutes. You can also try again now.';

const CHECK_LATE = 'The app cannot get the result from LHDN right now. LHDN already has this invoice, so do not send or issue it again. The app asks again by itself, but up to 10 minutes later than planned. You can also check again now.';

const CHECK_STOPPED = 'The app cannot get the result from LHDN right now. LHDN already has this invoice, so do not send or issue it again. The app no longer asks by itself, so check again in a few minutes.';

const CHECK_VALID = 'The app cannot ask LHDN right now. Nothing has changed, and this invoice is still valid here. Check again in a few minutes.';

const CANCEL_DOWN = 'The app cannot ask LHDN right now, so nothing has changed. Try to cancel this invoice again in a few minutes.';

const TIN_DOWN = 'The app cannot ask LHDN about the TIN right now, so the result has not changed. Check it again in a few minutes.';

beforeEach(function () {
    $this->travelTo('2026-12-27 02:00:00');
    Http::preventStrayRequests();
    config(['auth.guards.web.driver' => DevelopmentActor::DRIVER]);
    $queue = Queue::getFacadeRoot();
    Queue::fake();
    $this->company = Company::factory()->create(COMPANY_DETAILS);
    $user = User::factory()->create(['email' => DevelopmentActor::EMAIL]);
    $user->companies()->attach($this->company, ['role' => CompanyRole::Owner]);
    currentCompany()->runFor($this->company, fn () => MyInvoisConnection::factory()->create());
    $this->invoice = issuedIn($this->company);
    $this->url = "/api/companies/{$this->company->id}/invoices/{$this->invoice->id}";

    $this->working = Queue::fake();
    $this->breakQueue = fn () => Queue::shouldReceive('connection')->andThrow(new RedisException('getaddrinfo for secret-host failed'));

    // Really refused, and not a mock, because the login token of LHDN is in Redis as well.
    $this->breakRedis = function () use ($queue): void {
        config(['database.redis.default.port' => 1, 'database.redis.cache.port' => 1, 'queue.default' => 'redis', 'myinvois.token_store' => 'redis']);
        app()->forgetInstance('redis');
        Queue::swap($queue);
    };
    $tokenStore = config('myinvois.token_store');
    $this->repairRedis = function () use ($tokenStore): void {
        config(['myinvois.token_store' => $tokenStore]);
        Queue::swap($this->working);
    };

    $this->submission = fn (array $values) => currentCompany()->runFor($this->company, fn () => (new MyInvoisSubmission)->forceFill([
        'sales_document_id' => $this->invoice->id, 'issued_at' => now(), ...$values,
    ])->save());
    // An invoice that LHDN took this many minutes ago, and what LHDN says about it now.
    $this->submitted = function (int $minutesAgo, string $status = 'Submitted'): void {
        DB::table('sales_documents')->update(['status' => 'submitted']);
        ($this->submission)([
            'status' => 'accepted', 'submission_uid' => 'SUBMISSION1', 'document_uuid' => 'DOCUMENT1', 'answered_at' => now()->subMinutes($minutesAgo),
        ]);
        Http::fake([
            '*/connect/token' => Http::response(['access_token' => 'the-token', 'expires_in' => 3600]),
            '*/documentsubmissions/SUBMISSION1*' => Http::response(['documentSummary' => [['uuid' => 'DOCUMENT1', 'status' => $status]]]),
        ]);
    };
    // A valid invoice, and how LHDN answers when the app asks to cancel it.
    $this->valid = function (Closure $answer): void {
        ($this->submitted)(60, 'Valid');
        DB::table('sales_documents')->update(['status' => 'valid']);
        Http::fake(['*/documents/state/DOCUMENT1/state' => $answer]);
    };
    $this->cancel = fn (string $reason = 'Wrong buyer'): TestResponse => $this->postJson("{$this->url}/cancel", ['reason' => $reason]);
    $this->request = fn (): array => (array) DB::table('sales_documents')->where('id', $this->invoice->id)
        ->first(['status', 'cancel_requested_at', 'cancel_reason']);
    $this->timeline = fn (): array => $this->getJson($this->url)->assertOk()->json('data.timeline');
    // Runs the watchdog when the scheduler does, and says when it queued the job.
    $this->minutesUntil = function (string $job, string $since): ?float {
        ($this->repairRedis)();
        foreach (range(1, 30) as $run) {
            $this->travelTo(now()->startOfMinute()->addMinutes(5 - now()->minute % 5));
            $this->artisan('myinvois:resume-lost-jobs')->assertSuccessful();
            if (Queue::pushed($job)->isNotEmpty()) {
                return now()->diffInSeconds($since, true) / 60;
            }
        }

        return null;
    };
});

test('while Redis is down, sending answers 503 with a clear message, and the invoice is saved and waits', function (string $status) {
    DB::table('sales_documents')->update(['status' => $status, 'queued_at' => now()->subDays(2), 'resumed_at' => now()->subDay()]);
    Exceptions::fake();
    ($this->breakRedis)();

    $response = $this->postJson("{$this->url}/send")->assertServiceUnavailable();

    expect($response->json())->toBe(['message' => QUEUE_DOWN]);
    // The reason is for the log only.
    Exceptions::assertReported(RedisException::class);
    $this->assertDatabaseHas('sales_documents', [
        'id' => $this->invoice->id, 'status' => 'queued', 'queued_at' => '2026-12-27 02:00:00', 'resumed_at' => null,
    ]);
    expect(DB::table('audit_logs')->where('action', 'send_requested')->count())->toBe(1);
    $this->getJson($this->url)->assertOk()->assertJsonPath('data.status', 'queued')->assertJsonPath('data.lhdn.attention', null);
})->with(['queued', 'rejected', 'needs_reconciliation']);

test('a second try works once Redis is back', function () {
    ($this->breakRedis)();
    $this->postJson("{$this->url}/send")->assertServiceUnavailable();
    ($this->repairRedis)();

    $this->postJson("{$this->url}/send")->assertOk()->assertJsonPath('data.status', 'queued');

    Queue::assertPushedTimes(SubmitInvoice::class, 1);
});

test('without a second try, the app sends it by itself within the 10 minutes that it promises', function (string $time, ?int $plannedIn) {
    $this->travelTo("2026-12-27 {$time}");
    if ($plannedIn !== null) {
        // LHDN could not be reached before, and the next try is far away.
        ($this->submission)(['status' => 'pending', 'problem' => 'unavailable', 'retry_at' => now()->addMinutes($plannedIn)]);
    }
    ($this->breakRedis)();
    $this->postJson("{$this->url}/send")->assertServiceUnavailable();

    expect(($this->minutesUntil)(SubmitInvoice::class, "2026-12-27 {$time}"))->toBeGreaterThanOrEqual(5)->toBeLessThanOrEqual(10);
})->with([
    'just before a run' => ['02:04:59', null], 'at a run' => ['02:05:00', null], 'just after a run' => ['02:05:01', null],
    'with a try planned in an hour' => ['02:05:01', 60],
]);

test('while Redis is down, checking answers 503 and says that the next check can be late', function (string $break, string $time, ?string $plannedAt, ?string $resumedAt) {
    $this->travelTo("2026-12-27 {$time}");
    ($this->submitted)(60);
    DB::table('sales_documents')->update(['resumed_at' => $resumedAt]);
    DB::table('myinvois_submissions')->update(['retry_at' => $plannedAt]);
    Exceptions::fake();
    ($this->{$break})();

    $response = $this->postJson("{$this->url}/check")->assertServiceUnavailable();

    expect($response->json())->toBe(['message' => CHECK_LATE]);
    Exceptions::assertReported(RedisException::class);
    $this->getJson($this->url)->assertOk()->assertJsonPath('data.status', 'submitted')->assertJsonPath('data.lhdn.attention', null);
    // The page shows this time, so it must not lie in the past.
    $planned = DB::table('myinvois_submissions')->value('retry_at');
    expect($planned)->toBeGreaterThanOrEqual(now()->toDateTimeString())
        ->and(($this->minutesUntil)(FetchValidationResult::class, $planned))->toBeGreaterThanOrEqual(0)->toBeLessThanOrEqual(10);
})->with(['LHDN cannot be asked' => 'breakRedis', 'only the next check cannot be queued' => 'breakQueue'])->with([
    'just before a run' => ['02:04:59', null, null], 'just after a run' => ['02:05:01', null, null],
    'planned long ago' => ['02:05:01', '2026-12-27 01:30:00', null], 'planned in half an hour' => ['02:05:01', '2026-12-27 02:35:00', null],
    'started again by the watchdog before' => ['02:05:01', null, '2026-12-27 02:00:00'],
]);

test('while Redis is down, checking does not promise another check when there will be none', function (string $break, int $minutesAgo, ?string $problem) {
    ($this->submitted)($minutesAgo);
    DB::table('myinvois_submissions')->update(['problem' => $problem]);
    ($this->{$break})();

    expect($this->postJson("{$this->url}/check")->assertServiceUnavailable()->json())->toBe(['message' => CHECK_STOPPED]);

    $this->assertDatabaseHas('sales_documents', ['id' => $this->invoice->id, 'status' => 'submitted']);
    $this->getJson($this->url)->assertOk()->assertJsonPath('data.lhdn.retry_at', null)->assertJsonPath('data.lhdn.problem', $problem);
    expect(($this->minutesUntil)(FetchValidationResult::class, now()->toDateTimeString()))->toBeNull();
})->with([
    'a day later' => ['breakRedis', 1440, null], 'just before' => ['breakRedis', 1435, null], 'after LHDN was asked' => ['breakQueue', 1440, null],
    'the login was refused' => ['breakRedis', 60, 'login_refused'], 'a mistake in the app' => ['breakRedis', 60, 'unexpected'],
]);

test('while Redis is down, checking a valid invoice answers 503 and changes nothing', function () {
    ($this->submitted)(60);
    DB::table('sales_documents')->update(['status' => 'valid']);
    $before = (array) DB::table('sales_documents')->first();
    ($this->breakRedis)();

    expect($this->postJson("{$this->url}/check")->assertServiceUnavailable()->json())->toBe(['message' => CHECK_VALID])
        ->and((array) DB::table('sales_documents')->first())->toBe($before);
});

test('a result that LHDN has is shown, also when nothing can be queued', function () {
    ($this->submitted)(60, 'Valid');
    ($this->breakQueue)();

    $this->postJson("{$this->url}/check")->assertOk()->assertJsonPath('data.status', 'valid');
});

test('no error is shown when another worker saves the result while the queue fails', function () {
    ($this->submitted)(60);
    Queue::shouldReceive('connection')->andReturnUsing(function (): never {
        DB::table('sales_documents')->update(['status' => 'valid']);
        throw new RedisException('Redis is down');
    });

    $this->postJson("{$this->url}/check")->assertOk()->assertJsonPath('data.status', 'valid');
});

test('a second check works once Redis is back', function () {
    ($this->submitted)(60);
    ($this->breakRedis)();
    $this->postJson("{$this->url}/check")->assertServiceUnavailable();
    ($this->repairRedis)();

    $this->postJson("{$this->url}/check")->assertOk()->assertJsonPath('data.status', 'submitted');

    Queue::assertPushedTimes(FetchValidationResult::class, 1);
});

test('while Redis is down, cancelling answers 503, and no request is left that LHDN never got', function () {
    ($this->valid)(fn () => throw new LogicException('Not asked for'));
    Exceptions::fake();
    ($this->breakRedis)();

    $response = ($this->cancel)();

    Http::assertNothingSent();
    expect(($this->request)())->toBe(['status' => 'valid', 'cancel_requested_at' => null, 'cancel_reason' => null]);
    expect($response->assertServiceUnavailable()->json())->toBe(['message' => CANCEL_DOWN]);
    expect(array_column(($this->timeline)(), 'type'))->toBe(['issued', 'cancel_requested', 'cancel_not_sent']);
    // The reason is for the log only.
    Exceptions::assertReported(RedisException::class);
});

test('while Redis is down, a credit or debit note is not left as being cancelled either', function (string $folder, string $noun, Closure $issue) {
    ($this->valid)(fn () => throw new LogicException('Not asked for'));
    $note = $issue(currentCompany()->runFor($this->company, fn () => $this->invoice->refresh()));
    DB::table('sales_documents')->where('id', $note->id)->update(['status' => 'valid']);
    ($this->submission)(['sales_document_id' => $note->id, 'status' => 'accepted', 'document_uuid' => 'DOCUMENT2', 'answered_at' => now()]);
    ($this->breakRedis)();

    $this->postJson("/api/companies/{$this->company->id}/{$folder}/{$note->id}/cancel", ['reason' => 'Wrong amount'])
        ->assertServiceUnavailable()
        ->assertExactJson(['message' => str_replace('invoice', $noun, CANCEL_DOWN)]);

    Http::assertNothingSent();
    $this->assertDatabaseHas('sales_documents', ['id' => $note->id, 'status' => 'valid', 'cancel_requested_at' => null, 'cancel_reason' => null]);
})->with([
    'credit note' => ['credit-notes', 'credit note', fn (SalesDocument $invoice) => creditNoteOf($invoice)],
    'debit note' => ['debit-notes', 'debit note', fn (SalesDocument $invoice) => debitNoteOf($invoice)],
]);

test('cancelling works once Redis is back', function () {
    ($this->valid)(fn () => Http::response(['uuid' => 'DOCUMENT1', 'status' => 'Cancelled']));
    ($this->breakRedis)();
    ($this->cancel)()->assertServiceUnavailable();
    ($this->repairRedis)();

    ($this->cancel)()->assertOk()->assertJsonPath('data.status', 'cancelled');
});

test('nothing is pending when LHDN refuses the token and Redis is lost meanwhile', function () {
    ($this->valid)(function () {
        ($this->breakRedis)();

        return Http::response(status: 401);
    });

    ($this->cancel)()->assertServiceUnavailable()->assertExactJson(['message' => CANCEL_DOWN]);

    expect(($this->request)())->toBe(['status' => 'valid', 'cancel_requested_at' => null, 'cancel_reason' => null]);
});

test('an unclear cancellation stays visible when Redis is lost meanwhile, because LHDN may have done it', function () {
    ($this->valid)(function () {
        ($this->breakRedis)();

        return Http::failedConnection();
    });
    Exceptions::fake();

    $message = ($this->cancel)()->assertStatus(502)->json('message');

    expect($message)->toContain('LHDN gave no clear answer')
        // LHDN was asked, so the history must not say that it was not.
        ->and(array_column(($this->timeline)(), 'type'))->toBe(['issued', 'cancel_requested'])
        ->and(($this->request)())->toBe(['status' => 'valid', 'cancel_requested_at' => '2026-12-27 02:00:00', 'cancel_reason' => 'Wrong buyer']);
    Exceptions::assertReported(RedisException::class);
});

test('while Redis is down, another try does not hide an unclear cancellation', function () {
    ($this->valid)(fn () => throw new LogicException('Not asked for'));
    DB::table('sales_documents')->update(['cancel_requested_at' => '2026-12-27 01:00:00', 'cancel_reason' => 'First']);
    ($this->breakRedis)();

    ($this->cancel)('Second')->assertServiceUnavailable();

    expect(($this->request)())->toBe(['status' => 'valid', 'cancel_requested_at' => '2026-12-27 01:00:00', 'cancel_reason' => 'First']);
});

test('while Redis is down, checking a TIN answers 503 and keeps the last result', function (string $status, ?string $checkedAt) {
    $customer = customerIn($this->company, CUSTOMER_DETAILS);
    DB::table('customers')->where('id', $customer->id)->update(['tin_status' => $status, 'tin_checked_at' => $checkedAt]);
    Exceptions::fake();
    ($this->breakRedis)();

    $this->postJson("/api/companies/{$this->company->id}/customers/{$customer->id}/check-tin")
        ->assertServiceUnavailable()->assertExactJson(['message' => TIN_DOWN]);

    Http::assertNothingSent();
    Exceptions::assertReported(RedisException::class);
    $this->assertDatabaseHas('customers', ['id' => $customer->id, 'tin_status' => $status, 'tin_checked_at' => $checkedAt]);
})->with(['not checked' => ['not_checked', null], 'valid' => ['valid', '2026-12-01 00:00:00'], 'invalid' => ['invalid', '2026-12-01 00:00:00']]);

test('a TIN check that loses Redis after LHDN gave no result answers 503 too', function (int $status) {
    $customer = customerIn($this->company, CUSTOMER_DETAILS);
    Http::fake([
        '*/connect/token' => Http::response(['access_token' => 'the-token', 'expires_in' => 3600]),
        '*/taxpayer/validate/*' => function () use ($status) {
            ($this->breakRedis)();

            return Http::response(status: $status);
        },
    ]);
    $url = "/api/companies/{$this->company->id}/customers/{$customer->id}/check-tin";

    $this->postJson($url)->assertServiceUnavailable()->assertExactJson(['message' => TIN_DOWN]);

    expect(Customer::withoutGlobalScopes()->findOrFail($customer->id)->tin_checked_at)->toBeNull();
})->with(['the token was refused' => 401, 'too many requests' => 429]);

test('checking a TIN works once Redis is back', function () {
    $customer = customerIn($this->company, CUSTOMER_DETAILS);
    Http::fake(['*/connect/token' => Http::response(['access_token' => 'the-token', 'expires_in' => 3600]), '*/taxpayer/validate/*' => Http::response()]);
    $url = "/api/companies/{$this->company->id}/customers/{$customer->id}/check-tin";
    ($this->breakRedis)();
    $this->postJson($url)->assertServiceUnavailable();
    ($this->repairRedis)();

    $this->postJson($url)->assertOk()->assertJsonPath('data.tin_status', 'valid');
});
