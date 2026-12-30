<?php

use App\Auth\DevelopmentActor;
use App\Enums\CompanyRole;
use App\Jobs\FetchValidationResult;
use App\Jobs\SubmitInvoice;
use App\Models\Company;
use App\Models\MyInvoisConnection;
use App\Models\MyInvoisSubmission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

const QUEUE_DOWN = 'The app cannot send this invoice right now. It is saved and waiting, and the app tries again by itself, normally within 10 minutes. You can also try again now.';

const CHECK_LATE = 'LHDN has this invoice, but there is no final result yet. The app asks again by itself, but up to 10 minutes later than planned. You can also check again now.';

const CHECK_STOPPED = 'LHDN has this invoice, but there is no final result yet. The app no longer asks by itself, because a day has passed. Check again in a few minutes.';

beforeEach(function () {
    $this->travelTo('2026-12-27 02:00:00');
    Http::preventStrayRequests();
    config(['auth.guards.web.driver' => DevelopmentActor::DRIVER]);
    Queue::fake();
    $this->company = Company::factory()->create(COMPANY_DETAILS);
    $user = User::factory()->create(['email' => DevelopmentActor::EMAIL]);
    $user->companies()->attach($this->company, ['role' => CompanyRole::Owner]);
    currentCompany()->runFor($this->company, fn () => MyInvoisConnection::factory()->create());
    $this->invoice = issuedIn($this->company);
    $this->url = "/api/companies/{$this->company->id}/invoices/{$this->invoice->id}";

    $this->working = Queue::fake();
    $this->breakQueue = fn () => Queue::shouldReceive('connection')->andThrow(new RedisException('getaddrinfo for secret-host failed'));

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
    // Runs the watchdog when the scheduler does, and says when it queued the job.
    $this->minutesUntil = function (string $job, string $since): ?float {
        Queue::swap($this->working);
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
    ($this->breakQueue)();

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
    ($this->breakQueue)();
    $this->postJson("{$this->url}/send")->assertServiceUnavailable();
    Queue::swap($this->working);

    $this->postJson("{$this->url}/send")->assertOk()->assertJsonPath('data.status', 'queued');

    Queue::assertPushedTimes(SubmitInvoice::class, 1);
});

test('without a second try, the app sends it by itself within the 10 minutes that it promises', function (string $time, ?int $plannedIn) {
    $this->travelTo("2026-12-27 {$time}");
    if ($plannedIn !== null) {
        // LHDN could not be reached before, and the next try is far away.
        ($this->submission)(['status' => 'pending', 'problem' => 'unavailable', 'retry_at' => now()->addMinutes($plannedIn)]);
    }
    ($this->breakQueue)();
    $this->postJson("{$this->url}/send")->assertServiceUnavailable();

    expect(($this->minutesUntil)(SubmitInvoice::class, "2026-12-27 {$time}"))->toBeGreaterThanOrEqual(5)->toBeLessThanOrEqual(10);
})->with([
    'just before a run' => ['02:04:59', null], 'at a run' => ['02:05:00', null], 'just after a run' => ['02:05:01', null],
    'with a try planned in an hour' => ['02:05:01', 60],
]);

test('while Redis is down, checking answers 503 and says that the next check can be late', function (string $time, ?string $resumedAt) {
    $this->travelTo("2026-12-27 {$time}");
    ($this->submitted)(60);
    DB::table('sales_documents')->update(['resumed_at' => $resumedAt]);
    Exceptions::fake();
    ($this->breakQueue)();

    $response = $this->postJson("{$this->url}/check")->assertServiceUnavailable();

    expect($response->json())->toBe(['message' => CHECK_LATE]);
    Exceptions::assertReported(RedisException::class);
    $planned = now()->addSeconds(5)->toDateTimeString();
    $this->assertDatabaseHas('myinvois_submissions', ['status' => 'accepted', 'document_uuid' => 'DOCUMENT1', 'problem' => null, 'retry_at' => $planned]);
    $this->getJson($this->url)->assertOk()->assertJsonPath('data.status', 'submitted')->assertJsonPath('data.lhdn.attention', null);
    expect(($this->minutesUntil)(FetchValidationResult::class, $planned))->toBeLessThanOrEqual(10);
})->with([
    'just before a run' => ['02:04:59', null], 'just after a run' => ['02:05:01', null], 'started again by the watchdog before' => ['02:05:01', '2026-12-27 02:00:00'],
]);

test('while Redis is down, checking after the last day does not promise another check', function (int $minutesAgo) {
    ($this->submitted)($minutesAgo);
    ($this->breakQueue)();

    expect($this->postJson("{$this->url}/check")->assertServiceUnavailable()->json())->toBe(['message' => CHECK_STOPPED]);

    $this->assertDatabaseHas('sales_documents', ['id' => $this->invoice->id, 'status' => 'submitted']);
    $this->getJson($this->url)->assertOk()->assertJsonPath('data.lhdn.retry_at', null);
    expect(($this->minutesUntil)(FetchValidationResult::class, now()->toDateTimeString()))->toBeNull();
})->with(['a day later' => 1440, 'just before' => 1435]);

test('while Redis is down, a result that LHDN has is shown as always', function () {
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
    ($this->breakQueue)();
    $this->postJson("{$this->url}/check")->assertServiceUnavailable();
    Queue::swap($this->working);

    $this->postJson("{$this->url}/check")->assertOk()->assertJsonPath('data.status', 'submitted');

    Queue::assertPushedTimes(FetchValidationResult::class, 1);
});
