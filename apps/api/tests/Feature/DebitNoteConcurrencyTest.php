<?php

use App\Auth\DevelopmentActor;
use App\Enums\CompanyRole;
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

const DEBITS_AT_ONCE = 8;

beforeEach(function () {
    config(['auth.guards.web.driver' => DevelopmentActor::DRIVER]);
    $this->company = Company::factory()->create(COMPANY_DETAILS);
    currentCompany()->runFor($this->company, fn () => MyInvoisConnection::factory()->create());
    $user = User::factory()->create(['email' => DevelopmentActor::EMAIL]);
    $user->companies()->attach($this->company, ['role' => CompanyRole::Owner]);
    // One line of RM 100.00 without tax.
    $this->invoice = validIn($this->company, ['validated_at' => now()]);

    $this->post = fn (string $path, array $body, ?string $key = null): array => [
        'method' => 'POST', 'uri' => "/api/companies/{$this->company->id}/{$path}", 'headers' => $key === null ? [] : ['Idempotency-Key' => $key], 'body' => $body,
    ];
    $this->note = fn (string $kind, string $amount, string $key): array => ($this->post)(
        "invoices/{$this->invoice->id}/{$kind}", ['reason' => 'Price', 'lines' => [['line' => 1, 'amount' => $amount]]], $key,
    );
    $this->send = fn (array $requests, bool $inOrder = false): array => SimultaneousRequests::send(
        fn () => DB::table('sales_documents')->where('id', $this->invoice->id)->lockForUpdate()->first(),
        'limit 1 for update',
        $requests,
        $inOrder,
        // An unreachable server, so the notes stay queued.
        env: ['MYINVOIS_IDENTITY_URL' => 'http://127.0.0.1:9', 'MYINVOIS_API_URL' => 'http://127.0.0.1:9'],
    );
    $this->sum = fn (string $type): string => (string) (DB::table('sales_documents')->where('type', $type)->where('status', '!=', 'cancelled')->sum('total_payable') ?: '0.00');
});

test('many debit notes at once each get their own number', function () {
    $answers = ($this->send)(array_map(fn (int $turn): array => ($this->note)('debit-notes', '1', "key-{$turn}"), range(1, DEBITS_AT_ONCE)));

    expect(statuses($answers))->toBe([201 => DEBITS_AT_ONCE])
        ->and(DB::table('sales_documents')->where('type', 'debit_note')->orderBy('number')->pluck('number')->all())
        ->toBe(array_map(fn (int $number): string => "DN-00000{$number}", range(1, DEBITS_AT_ONCE)));
});

test('the same debit note many times at once is made once', function () {
    $answers = ($this->send)(array_fill(0, DEBITS_AT_ONCE, ($this->note)('debit-notes', '1', 'key-1')));

    expect(statuses($answers))->toBe([200 => DEBITS_AT_ONCE - 1, 201 => 1])->and(($this->sum)('debit_note'))->toBe('1.00');
});

test('credit notes at once never use the same debited amount twice', function () {
    ($this->send)([($this->note)('debit-notes', '20', 'debit')]);

    $answers = ($this->send)([($this->note)('credit-notes', '70', 'credit-1'), ($this->note)('credit-notes', '70', 'credit-2')]);

    expect(statuses($answers))->toBe([201 => 1, 422 => 1])->and(($this->sum)('credit_note'))->toBe('70.00');
});

test('a debit note is never both cancelled and credited', function (bool $cancelsFirst) {
    [$debit] = ($this->send)([($this->note)('debit-notes', '20', 'debit')]);
    letLhdnRefuse($debit['body']['data']['id']);
    $cancel = ($this->post)("debit-notes/{$debit['body']['data']['id']}/cancel", ['reason' => 'Mistake']);
    $credit = ($this->note)('credit-notes', '110', 'credit');

    $answers = ($this->send)($cancelsFirst ? [$cancel, $credit] : [$credit, $cancel], inOrder: true);

    // Usually the first one wins, but MySQL does not promise that. Never both, and never none.
    [$cancelled, $credited] = $cancelsFirst ? $answers : array_reverse($answers);
    expect([$cancelled['status'], $credited['status']])->toBeIn([[200, 422], [409, 201]]);
})->with(['cancel first' => true, 'credit first' => false]);

test('a payment and a cancelled debit note at once leave the right balance', function (bool $paysFirst) {
    [$debit] = ($this->send)([($this->note)('debit-notes', '20', 'debit')]);
    letLhdnRefuse($debit['body']['data']['id']);
    $cancel = ($this->post)("debit-notes/{$debit['body']['data']['id']}/cancel", ['reason' => 'Mistake']);
    $pay = ($this->post)("invoices/{$this->invoice->id}/payments", ['amount' => '120', 'paid_on' => '2026-12-26', 'method' => '03', 'reference' => null], 'pay');

    $answers = ($this->send)($paysFirst ? [$pay, $cancel] : [$cancel, $pay], inOrder: true);

    // Paying first is fine, and then a refund is due. Afterwards the balance is too low for it.
    [$paid, $cancelled] = $paysFirst ? $answers : array_reverse($answers);
    expect($cancelled['status'])->toBe(200)->and($paid['status'])->toBeIn([200, 422]);
    if ($paid['status'] === 422) {
        expect($paid['body']['errors']['amount'])->toBe(['The amount cannot be more than the balance of RM 100.00.']);
    }
})->with(['payment first' => true, 'cancel first' => false]);
