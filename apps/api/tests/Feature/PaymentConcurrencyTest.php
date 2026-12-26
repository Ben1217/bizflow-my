<?php

use App\Auth\DevelopmentActor;
use App\Enums\CompanyRole;
use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Tests\Support\SimultaneousRequests;

// Not RefreshDatabase: the requests run in other processes, which only see what is committed.
uses(DatabaseTruncation::class);

// The rows of the last test stay behind, so whatever runs next has to start from a fresh database.
afterAll(function () {
    RefreshDatabaseState::$migrated = false;
});

const PAYMENTS_AT_ONCE = 8;

// Only the locking read ends like this. The lookup of the address has no "for update".
const WAITS_TO_PAY = 'limit 1 for update';

beforeEach(function () {
    config(['auth.guards.web.driver' => DevelopmentActor::DRIVER]);
    $this->company = Company::factory()->create(COMPANY_DETAILS);
    $user = User::factory()->create(['email' => DevelopmentActor::EMAIL]);
    $user->companies()->attach($this->company, ['role' => CompanyRole::Owner]);
    $this->invoice = issuedIn($this->company);
    $this->url = "/api/companies/{$this->company->id}/invoices/{$this->invoice->id}";

    $this->payRequest = fn (string $amount, string $key): array => [
        'method' => 'POST', 'uri' => "{$this->url}/payments", 'headers' => ['Idempotency-Key' => $key],
        'body' => ['amount' => $amount, 'paid_on' => '2026-12-26', 'method' => '03', 'reference' => null],
    ];
    $this->voidRequest = fn (string $payment): array => [
        'method' => 'POST', 'uri' => "{$this->url}/payments/{$payment}/void", 'headers' => [], 'body' => [],
    ];
    $this->send = fn (array $requests, bool $inOrder = false): array => SimultaneousRequests::send(
        fn () => DB::table('sales_documents')->where('id', $this->invoice->id)->lockForUpdate()->first(),
        WAITS_TO_PAY,
        $requests,
        $inOrder,
    );
    $this->paid = fn (): string => bcadd((string) DB::table('payments')->whereNull('voided_at')->sum('amount'), '0', 2);
});

test('of many payments of the whole balance at once, only one is recorded', function () {
    $answers = ($this->send)(array_map(
        fn (int $turn): array => ($this->payRequest)('100', "key-{$turn}"),
        range(1, PAYMENTS_AT_ONCE),
    ));

    expect(statuses($answers))->toBe([200 => 1, 422 => PAYMENTS_AT_ONCE - 1])
        ->and(collect($answers)->where('status', 422)->pluck('body.errors')->unique()->values()->all())
        ->toBe([['amount' => ['The amount cannot be more than the balance of RM 0.00.']]])
        ->and(DB::table('payments')->count())->toBe(1)
        ->and(($this->paid)())->toBe('100.00')
        ->and(DB::table('audit_logs')->where('action', 'recorded')->count())->toBe(1);
});

test('partial payments at once stop exactly at the balance', function () {
    $answers = ($this->send)(array_map(
        fn (int $turn): array => ($this->payRequest)('25', "key-{$turn}"),
        range(1, PAYMENTS_AT_ONCE),
    ));

    $balances = collect($answers)->where('status', 200)->pluck('body.data.balance')->sort()->values()->all();
    expect(statuses($answers))->toBe([200 => 4, 422 => 4])
        // Each one saw the payments before it, and not an older balance.
        ->and($balances)->toBe(['0.00', '25.00', '50.00', '75.00'])
        ->and(($this->paid)())->toBe('100.00');
});

test('the same payment many times at once is recorded once', function () {
    $answers = ($this->send)(array_fill(0, PAYMENTS_AT_ONCE, ($this->payRequest)('40', 'key-1')));

    expect(statuses($answers))->toBe([200 => PAYMENTS_AT_ONCE])
        ->and(array_unique(array_column($answers, 'body'), SORT_REGULAR))->toHaveCount(1)
        ->and(DB::table('payments')->count())->toBe(1)
        ->and(($this->paid)())->toBe('40.00');
});

test('voiding and paying at once never counts more than the total', function (bool $voidsFirst) {
    $old = paymentOf($this->invoice, ['amount' => '100.00'])->id;
    $void = ($this->voidRequest)($old);
    $pay = ($this->payRequest)('100', 'key-1');

    $answers = ($this->send)($voidsFirst ? [$void, $pay] : [$pay, $void], inOrder: true);

    [$voided, $new] = $voidsFirst ? $answers : array_reverse($answers);
    // Usually the first one wins, but MySQL does not promise that. The new payment only fits after the void.
    expect($voided['status'])->toBe(200)
        ->and($new['status'])->toBeIn([200, 422])
        ->and(($this->paid)())->toBe($new['status'] === 200 ? '100.00' : '0.00')
        ->and(DB::table('payments')->where('id', $old)->whereNotNull('voided_at')->exists())->toBeTrue();
})->with(['void first' => true, 'payment first' => false]);

test('voiding a payment many times at once voids it once', function () {
    $payment = paymentOf($this->invoice, ['amount' => '100.00'])->id;

    $answers = ($this->send)(array_fill(0, PAYMENTS_AT_ONCE, ($this->voidRequest)($payment)));

    expect(statuses($answers))->toBe([200 => PAYMENTS_AT_ONCE])
        ->and(DB::table('audit_logs')->where('action', 'voided')->count())->toBe(1)
        ->and(($this->paid)())->toBe('0.00');
});
