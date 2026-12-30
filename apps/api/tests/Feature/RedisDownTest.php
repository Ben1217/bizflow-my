<?php

use App\Auth\DevelopmentActor;
use App\Enums\CompanyRole;
use App\Jobs\SubmitInvoice;
use App\Models\Company;
use App\Models\MyInvoisConnection;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

const QUEUE_DOWN = 'The app cannot send this invoice right now. It is saved and waiting, and the app tries again by itself in a few minutes. You can also try again now.';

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

test('without a second try, the app sends it by itself', function () {
    ($this->breakQueue)();
    $this->postJson("{$this->url}/send")->assertServiceUnavailable();
    Queue::swap($this->working);
    $this->travel(10)->minutes();

    $this->artisan('myinvois:resume-lost-jobs')->assertSuccessful();

    Queue::assertPushedTimes(SubmitInvoice::class, 1);
});
