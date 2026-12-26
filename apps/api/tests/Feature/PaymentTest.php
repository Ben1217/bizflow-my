<?php

use App\Auth\DevelopmentActor;
use App\Enums\CompanyRole;
use App\Models\Company;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

beforeEach(function () {
    // 02:00 on the 27th in Malaysia, while it is still the 26th in UTC.
    $this->travelTo('2026-12-26 18:00:00');
    config(['auth.guards.web.driver' => DevelopmentActor::DRIVER]);
    $this->company = Company::factory()->create(COMPANY_DETAILS);
    $this->otherCompany = Company::factory()->create(COMPANY_DETAILS);
    $this->user = User::factory()->create(['email' => DevelopmentActor::EMAIL]);
    $this->user->companies()->attach($this->company, ['role' => CompanyRole::Owner]);
    $this->url = "/api/companies/{$this->company->id}/invoices";

    $this->issued = fn (string $price = '100', array $changes = []): string => issuedIn($this->company, $price, $changes)->id;
    $this->input = fn (array $changes = []): array => [
        'amount' => '40.00', 'paid_on' => '2026-12-27', 'method' => '03', 'reference' => 'TRX-1', ...$changes,
    ];
    $this->pay = fn (string $id, array $changes = [], string $key = 'pay-1'): TestResponse => $this
        ->postJson("{$this->url}/{$id}/payments", ($this->input)($changes), ['Idempotency-Key' => $key]);
    $this->void = fn (string $id, string $payment): TestResponse => $this->postJson("{$this->url}/{$id}/payments/{$payment}/void");
});

/**
 * @return array{string, string, string}
 */
function paidState(TestResponse $response): array
{
    return [$response->json('data.payment_status'), $response->json('data.amount_paid'), $response->json('data.balance')];
}

test('an issued invoice starts unpaid, and a draft has no payment details', function () {
    $issued = $this->getJson("{$this->url}/".($this->issued)())->assertOk();
    $draft = $this->getJson("{$this->url}/".draftIn($this->company)->id)->assertOk();

    expect(paidState($issued))->toBe(['unpaid', '0.00', '100.00'])
        ->and($issued->json('data.payments'))->toBe([])
        ->and($draft->json('data'))->not->toHaveKeys(['payments', 'payment_status', 'amount_paid', 'balance']);
});

test('records a partial payment and then the rest', function () {
    $id = ($this->issued)();

    $partial = ($this->pay)($id)->assertOk();
    expect(paidState($partial))->toBe(['partial', '40.00', '60.00'])
        ->and($partial->json('data.payments'))->toBe([[
            'id' => $partial->json('data.payments.0.id'), 'amount' => '40.00', 'paid_on' => '2026-12-27',
            'method' => '03', 'reference' => 'TRX-1', 'voided_at' => null,
        ]]);

    $full = ($this->pay)($id, ['amount' => '60', 'reference' => null], 'pay-2')->assertOk();
    expect(paidState($full))->toBe(['paid', '100.00', '0.00']);
    $this->getJson("{$this->url}/{$id}")->assertExactJson($full->json());
    $this->assertDatabaseHas('payments', [
        'company_id' => $this->company->id, 'sales_document_id' => $id, 'amount' => '60.00', 'created_by' => $this->user->id,
    ]);
});

test('adds amounts up exactly', function () {
    $id = ($this->issued)('0.3');

    ($this->pay)($id, ['amount' => '0.1'], 'a')->assertOk();
    $last = ($this->pay)($id, ['amount' => '0.2'], 'b')->assertOk();

    expect(paidState($last))->toBe(['paid', '0.30', '0.00']);
});

test('the balance follows the total payable after five-sen rounding', function () {
    $id = ($this->issued)('100.02', ['round_to_five_sen' => true]);

    ($this->pay)($id, ['amount' => '100.02'])->assertUnprocessable()->assertOnlyJsonValidationErrors('amount');
    expect(paidState(($this->pay)($id, ['amount' => '100.00'])->assertOk()))->toBe(['paid', '100.00', '0.00']);
});

test('refuses more than the remaining balance', function () {
    $id = ($this->issued)();
    ($this->pay)($id)->assertOk();

    ($this->pay)($id, ['amount' => '60.01'], 'pay-2')
        ->assertUnprocessable()
        ->assertExactJson([
            'message' => 'The amount cannot be more than the balance of RM 60.00.',
            'errors' => ['amount' => ['The amount cannot be more than the balance of RM 60.00.']],
        ]);
    $this->assertDatabaseCount('payments', 1);
    $this->assertDatabaseMissing('payments', ['payment_key' => 'pay-2']);
});

test('refuses any payment of an invoice that is paid or has nothing to pay', function () {
    $paid = ($this->issued)();
    ($this->pay)($paid, ['amount' => '100'])->assertOk();
    $free = ($this->issued)('0');

    ($this->pay)($paid, ['amount' => '0.01'], 'pay-2')->assertUnprocessable()->assertOnlyJsonValidationErrors('amount');
    ($this->pay)($free, ['amount' => '0.01'], 'pay-3')->assertUnprocessable()->assertOnlyJsonValidationErrors('amount');
    expect(paidState($this->getJson("{$this->url}/{$free}")))->toBe(['paid', '0.00', '0.00']);
});

test('refuses invalid input', function (array $changes, string $field) {
    $id = ($this->issued)();

    ($this->pay)($id, $changes)->assertUnprocessable()->assertOnlyJsonValidationErrors($field);

    $this->assertDatabaseCount('payments', 0);
})->with([
    'zero' => [['amount' => '0.00'], 'amount'],
    'negative' => [['amount' => '-5'], 'amount'],
    'three decimals' => [['amount' => '1.005'], 'amount'],
    'a JSON number' => [['amount' => 10.5], 'amount'],
    'an exponent' => [['amount' => '1e1'], 'amount'],
    'no number' => [['amount' => 'ten'], 'amount'],
    'empty amount' => [['amount' => ''], 'amount'],
    'tomorrow in Malaysia' => [['paid_on' => '2026-12-28'], 'paid_on'],
    'year typed as 26' => [['paid_on' => '0026-12-05'], 'paid_on'],
    'last day before 2000' => [['paid_on' => '1999-12-31'], 'paid_on'],
    'no date' => [['paid_on' => null], 'paid_on'],
    'other date format' => [['paid_on' => '27/12/2026'], 'paid_on'],
    'unknown method' => [['method' => '09'], 'method'],
    'no method' => [['method' => null], 'method'],
    'long reference' => [['reference' => str_repeat('a', 101)], 'reference'],
    'unknown field' => [['voided_at' => '2026-12-27'], 'voided_at'],
]);

test('accepts the first and the last possible payment date', function (string $date) {
    $id = ($this->issued)();

    ($this->pay)($id, ['paid_on' => $date])->assertOk()->assertJsonPath('data.payments.0.paid_on', $date);
})->with(['2000-01-01', '2026-12-27']);

test('says why an old payment date is refused', function () {
    ($this->pay)(($this->issued)(), ['paid_on' => '0026-12-05'])->assertUnprocessable()
        ->assertJsonPath('errors.paid_on', ['The payment date cannot be before 2000. Check the year.']);
});

test('accepts every way to write an amount that the rules allow', function (string $amount, string $saved) {
    $id = ($this->issued)();

    ($this->pay)($id, ['amount' => $amount])->assertOk()->assertJsonPath('data.payments.0.amount', $saved);
})->with([['5', '5.00'], ['5.', '5.00'], ['.5', '0.50'], ['+5', '5.00'], ['005.5', '5.50']]);

test('the key is required', function () {
    $id = ($this->issued)();

    $this->postJson("{$this->url}/{$id}/payments", ($this->input)())
        ->assertUnprocessable()->assertOnlyJsonValidationErrors('idempotency_key');
});

test('the same key records a payment only once', function () {
    $id = ($this->issued)();
    $first = ($this->pay)($id)->assertOk();

    ($this->pay)($id, ['amount' => '40'])->assertOk()->assertExactJson($first->json());

    $this->assertDatabaseCount('payments', 1);
    $this->assertDatabaseCount('audit_logs', 2);
});

test('a key cannot stand for a different payment', function (array $changes, bool $sameInvoice) {
    $id = ($this->issued)();
    ($this->pay)($id)->assertOk();

    ($this->pay)($sameInvoice ? $id : ($this->issued)(), $changes)->assertConflict()->assertJson(['reason' => 'key_used']);

    $this->assertDatabaseCount('payments', 1);
})->with([
    'amount' => [['amount' => '41'], true],
    'date' => [['paid_on' => '2026-12-26'], true],
    'method' => [['method' => '01'], true],
    'reference' => [['reference' => null], true],
    'invoice' => [[], false],
]);

test('a refused payment does not use up its key', function () {
    $id = ($this->issued)();
    ($this->pay)($id, ['amount' => '101'])->assertUnprocessable();

    ($this->pay)($id)->assertOk();
});

test('a draft cannot be paid', function () {
    $id = draftIn($this->company, ['total_payable' => '100'])->id;

    ($this->pay)($id)->assertConflict()->assertJson(['reason' => 'not_issued']);

    $this->assertDatabaseCount('payments', 0);
});

test('voiding a payment restores the balance and the status', function () {
    $id = ($this->issued)();
    $first = ($this->pay)($id)->json('data.payments.0.id');
    ($this->pay)($id, ['amount' => '60'], 'pay-2')->assertOk();

    $voided = ($this->void)($id, $first)->assertOk();
    expect(paidState($voided))->toBe(['partial', '60.00', '40.00'])
        ->and($voided->json('data.payments.0.voided_at'))->not->toBeNull()
        ->and($voided->json('data.payments.1.voided_at'))->toBeNull();

    ($this->pay)($id, ['amount' => '40.01'], 'pay-3')->assertUnprocessable();
    expect(paidState(($this->pay)($id, ['amount' => '40'], 'pay-4')->assertOk()))->toBe(['paid', '100.00', '0.00']);
    $this->assertDatabaseHas('payments', ['id' => $first, 'voided_by' => $this->user->id]);
});

test('voiding the only payment makes the invoice unpaid, and voiding again changes nothing', function () {
    $id = ($this->issued)();
    $payment = ($this->pay)($id, ['amount' => '100'])->json('data.payments.0.id');

    $voided = ($this->void)($id, $payment)->assertOk();
    $this->travel(1)->hours();

    expect(paidState($voided))->toBe(['unpaid', '0.00', '100.00']);
    ($this->void)($id, $payment)->assertOk()->assertExactJson($voided->json());
    expect(DB::table('audit_logs')->where('action', 'voided')->count())->toBe(1);
});

test('recording and voiding are logged without the reference', function () {
    $id = ($this->issued)();
    $payment = ($this->pay)($id)->json('data.payments.0.id');
    ($this->void)($id, $payment)->assertOk();

    $logs = DB::table('audit_logs')->where('subject_type', 'payment')->orderBy('created_at')->orderBy('id')->get();
    expect($logs->pluck('action')->all())->toBe(['recorded', 'voided'])
        ->and($logs->pluck('subject_id')->unique()->all())->toBe([$payment])
        ->and($logs->pluck('user_id')->unique()->all())->toBe([$this->user->id])
        ->and(json_decode($logs[0]->details, true))->toEqual(['invoice_id' => $id, 'amount' => '40.00']);
});

test('payments leave the issued invoice itself untouched', function () {
    $id = ($this->issued)();
    $row = fn (): object => DB::table('sales_documents')->find($id);
    $before = $row();

    ($this->void)($id, ($this->pay)($id)->json('data.payments.0.id'))->assertOk();

    expect($row())->toEqual($before);
});

test('a copy of a paid invoice has no payments', function () {
    $id = ($this->issued)();
    ($this->pay)($id)->assertOk();

    $copy = $this->postJson("{$this->url}/{$id}/duplicate")->assertCreated()->json('data');

    expect($copy)->not->toHaveKey('payments')
        ->and(DB::table('payments')->where('sales_document_id', $copy['id'])->exists())->toBeFalse();
});

test('T-24: payments cannot reach an invoice of another company', function () {
    $foreign = issuedIn($this->otherCompany);
    $payment = paymentOf($foreign);
    $own = ($this->issued)();

    ($this->pay)($foreign->id)->assertNotFound();
    ($this->void)($foreign->id, $payment->id)->assertNotFound();
    ($this->void)($own, $payment->id)->assertNotFound();
    $this->postJson("/api/companies/{$this->otherCompany->id}/invoices/{$foreign->id}/payments", ($this->input)(), ['Idempotency-Key' => 'x'])
        ->assertNotFound();

    expect(DB::table('payments')->get(['id', 'voided_at'])->all())->toEqual([(object) ['id' => $payment->id, 'voided_at' => null]]);
});

test('a payment is only voided through its own invoice', function () {
    $payment = ($this->pay)(($this->issued)())->json('data.payments.0.id');

    ($this->void)(($this->issued)(), $payment)->assertNotFound();

    $this->assertDatabaseHas('payments', ['id' => $payment, 'voided_at' => null]);
});

test('companies can use the same key', function () {
    paymentOf(issuedIn($this->otherCompany), ['payment_key' => 'pay-1']);

    ($this->pay)(($this->issued)())->assertOk();
});

test('the model refuses to change or delete a payment', function (Closure $write) {
    $payment = paymentOf(issuedIn($this->company), ['voided_at' => now(), 'voided_by' => $this->user->id]);

    currentCompany()->runFor($this->company, fn () => expect(fn () => $write($payment))->toThrow(LogicException::class));
})->with([
    'amount' => [fn (Payment $payment) => $payment->forceFill(['amount' => '1'])->save()],
    'undo the void' => [fn (Payment $payment) => $payment->forceFill(['voided_at' => null, 'voided_by' => null])->save()],
    'delete' => [fn (Payment $payment) => $payment->delete()],
]);

test('the database refuses impossible payments', function (Closure $changes) {
    $payment = paymentOf(issuedIn($this->company));

    expect(fn () => DB::table('payments')->where('id', $payment->id)->update($changes($this)))->toThrow(QueryException::class);
})->with([
    'zero' => [fn () => ['amount' => '0']],
    'negative' => [fn () => ['amount' => '-1']],
    'voided by nobody' => [fn () => ['voided_at' => '2026-12-27 00:00:00']],
    'invoice of another company' => [fn ($test) => ['sales_document_id' => issuedIn($test->otherCompany)->id]],
]);

test('the list shows how much of each issued invoice is paid, with one query for all', function () {
    draftIn($this->company);
    $unpaid = ($this->issued)();
    $partial = ($this->issued)();
    $paid = ($this->issued)();
    ($this->pay)($partial, key: 'a')->assertOk();
    ($this->pay)($paid, ['amount' => '100'], 'b')->assertOk();
    ($this->void)($unpaid, ($this->pay)($unpaid, key: 'c')->json('data.payments.0.id'))->assertOk();

    DB::enableQueryLog();
    $rows = $this->getJson($this->url)->assertOk()->json('data');

    expect(array_map(fn (array $row): ?string => $row['payment_status'] ?? null, $rows))->toBe(['paid', 'partial', 'unpaid', null])
        ->and(collect(DB::getQueryLog())->filter(fn (array $query): bool => str_contains($query['query'], 'payments')))->toHaveCount(1);
});
