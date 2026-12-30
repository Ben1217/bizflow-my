<?php

use App\Actions\ChangeStock;
use App\Auth\DevelopmentActor;
use App\Enums\CompanyRole;
use App\Enums\StockReason;
use App\Models\Company;
use App\Models\MyInvoisConnection;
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

const NOTES_AT_ONCE = 8;

beforeEach(function () {
    config(['auth.guards.web.driver' => DevelopmentActor::DRIVER]);
    $this->company = Company::factory()->create(COMPANY_DETAILS);
    $user = User::factory()->create(['email' => DevelopmentActor::EMAIL]);
    $user->companies()->attach($this->company, ['role' => CompanyRole::Owner]);
    $product = productIn($this->company, ['track_stock' => true]);
    currentCompany()->runFor($this->company, fn () => app(ChangeStock::class)
        ->handle($product, StockReason::OpeningBalance, '10', note: null, user: null));
    $rate = taxRateIn($this->company, ['name' => 'Service tax', 'percentage' => '8.00']);
    // 5 units of RM 10.00 with 8% tax, so RM 54.00.
    $this->invoice = validIn($this->company, ['validated_at' => now()], ['lines' => [[
        'product_id' => $product->id, 'description' => 'Network cable', 'classification_code' => '022', 'unit_code' => 'MTR',
        'quantity' => '5', 'unit_price' => '10', 'discount' => '0', 'tax_rate_id' => $rate->id,
    ]]]);
    $this->base = "/api/companies/{$this->company->id}";

    $this->post = fn (string $path, array $body, ?string $key = null): array => [
        'method' => 'POST', 'uri' => "{$this->base}/{$path}", 'headers' => $key === null ? [] : ['Idempotency-Key' => $key], 'body' => $body,
    ];
    $this->credit = fn (string $quantity, string $key): array => ($this->post)("invoices/{$this->invoice->id}/credit-notes", [
        'reason' => 'Damaged', 'lines' => [['line' => 1, 'quantity' => $quantity, 'goods_returned' => true]],
    ], $key);
    $this->send = fn (array $requests, bool $inOrder = false): array => SimultaneousRequests::send(
        fn () => DB::table('sales_documents')->where('id', $this->invoice->id)->lockForUpdate()->first(),
        'limit 1 for update',
        $requests,
        $inOrder,
    );
    $this->active = fn () => DB::table('sales_documents')->where('type', 'credit_note')->where('status', '!=', 'cancelled');
    $this->stock = fn (): string => DB::table('stock_levels')->value('quantity');
});

test('two notes at the same moment cannot go over the limit', function () {
    $answers = ($this->send)([($this->credit)('3', 'key-1'), ($this->credit)('3', 'key-2')]);

    expect(statuses($answers))->toBe([201 => 1, 422 => 1])
        ->and(collect($answers)->firstWhere('status', 422)['body']['errors'])->toBe(['lines.0.quantity' => ['Line 1: at most 2 can still be credited.']])
        ->and(($this->active)()->pluck('total_payable')->all())->toBe(['32.40'])
        ->and(($this->stock)())->toBe('8.0000');
});

test('many notes at once stop exactly at the original, each with its own number', function () {
    $answers = ($this->send)(array_map(fn (int $turn): array => ($this->credit)('1', "key-{$turn}"), range(1, NOTES_AT_ONCE)));

    expect(statuses($answers))->toBe([201 => 5, 422 => 3])
        ->and(($this->active)()->orderBy('number')->pluck('number')->all())->toBe(['CN-000001', 'CN-000002', 'CN-000003', 'CN-000004', 'CN-000005'])
        ->and((string) ($this->active)()->sum('total_payable'))->toBe('54.00')
        ->and(($this->stock)())->toBe('10.0000');
});

test('the same note many times at once is made once', function () {
    $answers = ($this->send)(array_fill(0, NOTES_AT_ONCE, ($this->credit)('2', 'key-1')));

    expect(statuses($answers))->toBe([200 => NOTES_AT_ONCE - 1, 201 => 1])
        ->and(($this->active)()->count())->toBe(1)
        ->and(($this->stock)())->toBe('7.0000');
});

test('cancelling a note many times at once takes its stock back once', function () {
    [$created] = ($this->send)([($this->credit)('2', 'key-1')]);
    $cancel = ($this->post)("credit-notes/{$created['body']['data']['id']}/cancel", ['reason' => 'Mistake']);

    $answers = ($this->send)(array_fill(0, NOTES_AT_ONCE, $cancel));

    expect(statuses($answers))->toBe([200 => NOTES_AT_ONCE])
        ->and(($this->active)()->count())->toBe(0)
        ->and(($this->stock)())->toBe('5.0000')
        ->and(DB::table('stock_movements')->where('reason', 'return_cancelled')->count())->toBe(1);
});

test('a payment and a note at once never leave more paid than the balance allowed', function (bool $paysFirst) {
    $pay = ($this->post)("invoices/{$this->invoice->id}/payments", ['amount' => '54', 'paid_on' => '2026-12-26', 'method' => '03', 'reference' => null], 'pay-1');
    $credit = ($this->credit)('5', 'key-1');

    $answers = ($this->send)($paysFirst ? [$pay, $credit] : [$credit, $pay], inOrder: true);

    // Usually the first one wins, but MySQL does not promise that. Paying first is fine, and then a refund is due.
    [$paid, $credited] = $paysFirst ? $answers : array_reverse($answers);
    expect($credited['status'])->toBe(201)->and($paid['status'])->toBeIn([200, 422]);
    if ($paid['status'] === 422) {
        expect($paid['body']['errors']['amount'])->toBe(['The amount cannot be more than the balance of RM 0.00.']);
    }
})->with(['payment first' => true, 'note first' => false]);

test('an invoice is never both credited and cancelled', function (bool $cancelsFirst) {
    // An unreachable server: a request that LHDN never got is taken back, so only the order at the lock matters here.
    currentCompany()->runFor($this->company, fn () => MyInvoisConnection::factory()->create());
    $cancel = ($this->post)("invoices/{$this->invoice->id}/cancel", ['reason' => 'Wrong buyer']);
    $credit = ($this->credit)('1', 'key-1');

    $answers = SimultaneousRequests::send(
        fn () => DB::table('sales_documents')->where('id', $this->invoice->id)->lockForUpdate()->first(),
        'limit 1 for update',
        $cancelsFirst ? [$cancel, $credit] : [$credit, $cancel],
        inOrder: true,
        env: ['MYINVOIS_IDENTITY_URL' => 'http://127.0.0.1:9', 'MYINVOIS_API_URL' => 'http://127.0.0.1:9'],
    );

    [$cancelled, $credited] = $cancelsFirst ? $answers : array_reverse($answers);
    // 502: the cancelling got past the lock and to LHDN. 409: the other one was there first.
    expect($cancelled['status'])->toBeIn([409, 502])->and($credited['status'])->toBeIn([201, 409]);
    if ($cancelled['status'] === 409) {
        expect($credited['status'])->toBe(201)->and($cancelled['body']['message'])->toContain('credit note');
    }
})->with(['cancel first' => true, 'note first' => false]);
