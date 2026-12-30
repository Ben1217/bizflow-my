<?php

use App\Actions\ChangeStock;
use App\Actions\FinishCancellation;
use App\Auth\DevelopmentActor;
use App\Enums\CompanyRole;
use App\Enums\StockReason;
use App\Models\Company;
use App\Models\CreditNote;
use App\Models\MyInvoisConnection;
use App\Models\SalesDocument;
use App\Models\User;
use Illuminate\Foundation\Console\ServeCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

beforeEach(function () {
    // 02:00 on the 27th in Malaysia, while it is still the 26th in UTC.
    $this->travelTo('2026-12-26 18:00:00');
    Http::preventStrayRequests();
    config(['auth.guards.web.driver' => DevelopmentActor::DRIVER]);
    $this->company = Company::factory()->create(COMPANY_DETAILS);
    $this->user = User::factory()->create(['email' => DevelopmentActor::EMAIL]);
    $this->user->companies()->attach($this->company, ['role' => CompanyRole::Owner]);
    $this->base = "/api/companies/{$this->company->id}";

    $this->product = productIn($this->company, ['sku' => 'CBL-001', 'name' => 'Network cable', 'track_stock' => true]);
    $this->moveStock = fn (StockReason $reason, string $quantity, ?string $note = null) => currentCompany()->runFor(
        $this->company,
        fn () => app(ChangeStock::class)->handle($this->product, $reason, $quantity, note: $note, user: null),
    );
    ($this->moveStock)(StockReason::OpeningBalance, '10');
    $this->rate = taxRateIn($this->company, ['name' => 'Service tax', 'tax_type_code' => '02', 'percentage' => '8.00']);

    $this->line = fn (array $changes = []): array => [
        'product_id' => $this->product->id, 'description' => 'Network cable', 'classification_code' => '022', 'unit_code' => 'MTR',
        'quantity' => '5', 'unit_price' => '10', 'discount' => '0', 'tax_rate_id' => $this->rate->id, ...$changes,
    ];
    // By default 5 units of RM 10.00 with 8% tax, so RM 54.00.
    $this->valid = fn (array $lines = [[]], array $changes = []): SalesDocument => validIn($this->company, changes: [
        'lines' => array_map($this->line, $lines), ...$changes,
    ]);

    $this->quantity = fn (string $quantity, bool $returned = false, int $line = 1): array => ['line' => $line, 'quantity' => $quantity, 'goods_returned' => $returned];
    $this->amount = fn (string $amount, int $line = 1): array => ['line' => $line, 'amount' => $amount];
    $this->credit = fn (SalesDocument $invoice, array $lines, string $key = 'note-1', mixed $reason = 'Damaged in transport'): TestResponse => $this
        ->postJson("{$this->base}/invoices/{$invoice->id}/credit-notes", ['reason' => $reason, 'lines' => $lines], ['Idempotency-Key' => $key]);
    $this->cancelNote = fn (string $id, mixed $reason = 'Entered by mistake'): TestResponse => $this
        ->postJson("{$this->base}/credit-notes/{$id}/cancel", ['reason' => $reason]);
    $this->pay = fn (SalesDocument $invoice, string $amount, string $key = 'pay-1'): TestResponse => $this->postJson(
        "{$this->base}/invoices/{$invoice->id}/payments",
        ['amount' => $amount, 'paid_on' => '2026-12-27', 'method' => '03', 'reference' => null],
        ['Idempotency-Key' => $key],
    );
    $this->invoiceState = fn (SalesDocument $invoice): array => $this->getJson("{$this->base}/invoices/{$invoice->id}")->assertOk()->json('data');
    $this->money = fn (SalesDocument $invoice): array => collect(($this->invoiceState)($invoice))
        ->only(['payment_status', 'amount_credited', 'amount_paid', 'balance', 'refund_due'])->all();
    $this->left = fn (SalesDocument $invoice): array => ($this->invoiceState)($invoice)['credit_left'];
    $this->stock = fn (): string => DB::table('stock_levels')->where('product_id', $this->product->id)->value('quantity');
    $this->notes = fn (): int => DB::table('sales_documents')->where('type', 'credit_note')->count();
    $this->cancelOnLhdnWebsite = fn (SalesDocument $invoice) => currentCompany()->runFor(
        $this->company, fn () => app(FinishCancellation::class)->handle($invoice->id, 'At LHDN', now(), null),
    );
});

/*
 * Creating
 */

test('credits a quantity with the tax of the original line, under a number of its own', function () {
    $invoice = ($this->valid)();
    // Today's rates and details no longer matter.
    DB::table('tax_rates')->where('id', $this->rate->id)->update(['percentage' => '10.00', 'name' => 'New tax']);
    DB::table('customers')->update(['name' => 'New name']);
    DB::table('companies')->update(['name' => 'New company']);

    $note = ($this->credit)($invoice, [($this->quantity)('2')])->assertCreated()->json('data');

    expect($note)->toMatchArray([
        'number' => 'CN-000001', 'status' => 'not_sent', 'reason' => 'Damaged in transport', 'issue_date' => '2026-12-27',
        'customer_name' => 'Kedai Maju',
        'invoice' => ['id' => $invoice->id, 'number' => $invoice->number, 'status' => 'valid'],
        'tax_subtotals' => [['tax_type_code' => '02', 'taxable' => '20.00', 'tax' => '1.60']],
        'total_excluding_tax' => '20.00', 'total_tax' => '1.60', 'total_including_tax' => '21.60', 'rounding' => '0.00',
        'total_payable' => '21.60', 'cancelled_at' => null, 'cancel_reason' => null,
    ])->and($note['seller']['name'])->toBe('Syarikat Contoh Sdn. Bhd.')
        ->and($note['lines'])->toHaveCount(1)
        ->and($note['lines'][0])->toMatchArray([
            'original_line' => 1, 'credits' => 'quantity', 'goods_returned' => false, 'description' => 'Network cable',
            'product_sku' => 'CBL-001', 'quantity' => '2.0000', 'unit_code' => 'MTR', 'unit_price' => '10.0000', 'discount' => '0.00',
            'tax_name' => 'Service tax', 'tax_type_code' => '02', 'tax_percentage' => '8.00',
            'gross' => '20.00', 'taxable' => '20.00', 'tax' => '1.60', 'total' => '21.60',
        ]);
    $this->getJson("{$this->base}/credit-notes/{$note['id']}")->assertOk()->assertExactJson(['data' => $note]);
    $this->assertDatabaseHas('audit_logs', ['action' => 'issued', 'subject_type' => 'credit_note', 'subject_id' => $note['id'], 'user_id' => $this->user->id]);
});

test('credits an amount before tax, which returns no stock and leaves the quantity', function () {
    $invoice = ($this->valid)();

    $note = ($this->credit)($invoice, [($this->amount)('12.50')])->assertCreated()->json('data');

    expect($note['lines'][0])->toMatchArray([
        'credits' => 'amount', 'goods_returned' => null, 'quantity' => '1.0000', 'unit_code' => 'C62', 'unit_price' => '12.5000',
        'taxable' => '12.50', 'tax' => '1.00', 'total' => '13.50', 'tax_type_code' => '02', 'tax_percentage' => '8.00',
    ])->and(($this->left)($invoice))->toBe([['line' => 1, 'quantity' => '5.0000', 'taxable' => '37.50', 'tax' => '3.00']])
        ->and(($this->stock)())->toBe('5.0000');
});

test('credits several lines in one note, in the order of the invoice', function () {
    $invoice = ($this->valid)([[], ['product_id' => null, 'description' => 'Installation', 'unit_price' => '40', 'quantity' => '1'], ['description' => 'Spare']]);

    $note = ($this->credit)($invoice, [($this->quantity)('1', line: 3), ($this->amount)('15', line: 2)])->assertCreated()->json('data');

    expect(array_column($note['lines'], 'original_line'))->toBe([2, 3])
        ->and(array_column($note['lines'], 'description'))->toBe(['Installation', 'Spare'])
        ->and($note['total_payable'])->toBe('27.00');
});

test('invoices and credit notes count separately', function () {
    $first = ($this->valid)();
    ($this->credit)($first, [($this->quantity)('1')], 'a')->assertCreated()->assertJsonPath('data.number', 'CN-000001');
    ($this->credit)($first, [($this->quantity)('1')], 'b')->assertCreated()->assertJsonPath('data.number', 'CN-000002');

    expect(issuedIn($this->company)->number)->toBe('INV-000002');
});

test('uses its own prefix, and refuses one that invoices use', function () {
    $invoice = ($this->valid)();
    config(['invoicing.credit_note_number_prefix' => 'KREDIT']);
    ($this->credit)($invoice, [($this->quantity)('1')])->assertCreated()->assertJsonPath('data.number', 'KREDIT-000001');

    config(['invoicing.credit_note_number_prefix' => 'inv']);
    ($this->credit)($invoice, [($this->quantity)('1')], 'note-2')->assertServerError();
    expect(($this->notes)())->toBe(1);
});

test('"artisan serve" passes both number prefixes on', function () {
    expect(ServeCommand::$passthroughVariables)->toContain('INVOICE_NUMBER_PREFIX', 'CREDIT_NOTE_NUMBER_PREFIX');
});

test('the same request again returns the same note', function () {
    $invoice = ($this->valid)();
    $first = ($this->credit)($invoice, [($this->quantity)('2', true)])->assertCreated();
    $again = ($this->credit)($invoice, [($this->quantity)('2.0', true)])->assertOk();

    expect($again->json())->toBe($first->json())
        ->and(($this->notes)())->toBe(1)
        ->and(($this->stock)())->toBe('7.0000');
});

test('refuses a key that was used for something else', function (Closure $request) {
    $invoice = ($this->valid)();
    $other = validIn($this->company, ['document_uuid' => 'DOCUMENT2'], ['lines' => [($this->line)(['quantity' => '2'])]]);
    ($this->credit)($invoice, [($this->quantity)('2')])->assertCreated();

    $request->call($this, $invoice, $other)->assertConflict()->assertJsonPath('reason', 'key_used');
    expect(($this->notes)())->toBe(1);
})->with([
    'another quantity' => [fn ($invoice, $other) => ($this->credit)($invoice, [($this->quantity)('1')])],
    'goods came back' => [fn ($invoice, $other) => ($this->credit)($invoice, [($this->quantity)('2', true)])],
    'an amount' => [fn ($invoice, $other) => ($this->credit)($invoice, [($this->amount)('20')])],
    'another reason' => [fn ($invoice, $other) => ($this->credit)($invoice, [($this->quantity)('2')], reason: 'Other')],
    'another invoice' => [fn ($invoice, $other) => ($this->credit)($other, [($this->quantity)('2')])],
    'the key of an invoice' => [fn ($invoice, $other) => ($this->credit)($invoice, [($this->quantity)('2')], (string) DB::table('sales_documents')->where('id', $invoice->id)->value('issue_key'))],
]);

test('issuing an invoice refuses the key of a credit note', function () {
    ($this->credit)(($this->valid)(), [($this->quantity)('2')], 'shared-key')->assertCreated();
    currentCompany()->runFor($this->company, fn () => MyInvoisConnection::factory()->create());
    $draft = $this->postJson("{$this->base}/invoices", [
        'customer_id' => customerIn($this->company, CUSTOMER_DETAILS)->id, 'due_date' => null, 'payment_terms' => null, 'notes' => null,
        'round_to_five_sen' => false, 'lines' => [($this->line)(['quantity' => '1'])],
    ])->assertCreated()->json('data');

    $this->postJson("{$this->base}/invoices/{$draft['id']}/issue", ['version' => $draft['version']], ['Idempotency-Key' => 'shared-key'])
        ->assertUnprocessable()->assertOnlyJsonValidationErrors('idempotency_key');
    expect(DB::table('sales_documents')->where('id', $draft['id'])->value('status'))->toBe('draft');
});

test('refuses invalid input', function (array $body, string|array $field) {
    $invoice = ($this->valid)();

    $this->postJson("{$this->base}/invoices/{$invoice->id}/credit-notes", ['reason' => 'Damaged', 'lines' => [($this->quantity)('1')], ...$body], ['Idempotency-Key' => 'k'])
        ->assertUnprocessable()->assertOnlyJsonValidationErrors($field);
    expect(($this->notes)())->toBe(0);
})->with([
    'no reason' => [['reason' => ''], 'reason'],
    'long reason' => [['reason' => str_repeat('a', 301)], 'reason'],
    'no lines' => [['lines' => []], 'lines'],
    'unknown line' => [['lines' => [['line' => 2, 'quantity' => '1', 'goods_returned' => false]]], 'lines.0.line'],
    'the same line twice' => [['lines' => [['line' => 1, 'amount' => '1'], ['line' => 1, 'amount' => '1']]], ['lines.0.line', 'lines.1.line']],
    'zero quantity' => [['lines' => [['line' => 1, 'quantity' => '0', 'goods_returned' => false]]], 'lines.0.quantity'],
    'negative quantity' => [['lines' => [['line' => 1, 'quantity' => '-1', 'goods_returned' => false]]], 'lines.0.quantity'],
    'quantity as a number' => [['lines' => [['line' => 1, 'quantity' => 1, 'goods_returned' => false]]], 'lines.0.quantity'],
    'five decimals' => [['lines' => [['line' => 1, 'quantity' => '1.00001', 'goods_returned' => false]]], 'lines.0.quantity'],
    'zero amount' => [['lines' => [['line' => 1, 'amount' => '0.00']]], 'lines.0.amount'],
    'amount with three decimals' => [['lines' => [['line' => 1, 'amount' => '1.005']]], 'lines.0.amount'],
    'neither' => [['lines' => [['line' => 1]]], 'lines.0.quantity'],
    'both' => [['lines' => [['line' => 1, 'quantity' => '1', 'amount' => '1', 'goods_returned' => false]]], ['lines.0.amount', 'lines.0.goods_returned']],
    'goods not answered' => [['lines' => [['line' => 1, 'quantity' => '1']]], 'lines.0.goods_returned'],
    'goods with an amount' => [['lines' => [['line' => 1, 'amount' => '1', 'goods_returned' => true]]], 'lines.0.goods_returned'],
    'unknown field' => [['number' => 'CN-9'], 'number'],
]);

test('needs an Idempotency-Key', function () {
    $invoice = ($this->valid)();

    $this->postJson("{$this->base}/invoices/{$invoice->id}/credit-notes", ['reason' => 'x', 'lines' => [($this->quantity)('1')]])
        ->assertUnprocessable()->assertOnlyJsonValidationErrors('idempotency_key');
});

test('T-21: refuses a credit note for an invoice that is not valid', function (string $status) {
    $invoice = ($this->valid)();
    DB::table('sales_documents')->where('id', $invoice->id)->update([
        'status' => $status, 'number' => $status === 'draft' ? null : $invoice->number, 'cancelled_at' => $status === 'cancelled' ? now() : null,
    ]);

    ($this->credit)($invoice, [($this->quantity)('1')])->assertConflict()->assertJsonPath('reason', 'not_valid');
    $this->postJson("{$this->base}/invoices/{$invoice->id}/credit-notes/preview", ['lines' => [($this->quantity)('1')]])->assertConflict();

    expect(($this->notes)())->toBe(0)->and(DB::table('document_sequences')->where('document_type', 'credit_note')->exists())->toBeFalse();
})->with(['draft', 'queued', 'needs_reconciliation', 'submitted', 'invalid', 'rejected', 'cancelled']);

test('refuses a credit note while LHDN is asked to cancel the invoice', function () {
    $invoice = ($this->valid)();
    DB::table('sales_documents')->where('id', $invoice->id)->update(['cancel_requested_at' => now()]);

    ($this->credit)($invoice, [($this->quantity)('1')])->assertConflict()->assertJsonPath('reason', 'being_cancelled');
});

/*
 * Limits
 */

test('M-10: after half of a line, only the other half can still be credited', function () {
    $invoice = ($this->valid)([['quantity' => '10']]);
    ($this->credit)($invoice, [($this->quantity)('5')], 'half')->assertCreated()->assertJsonPath('data.total_payable', '54.00');
    expect(($this->left)($invoice))->toBe([['line' => 1, 'quantity' => '5.0000', 'taxable' => '50.00', 'tax' => '4.00']]);

    ($this->credit)($invoice, [($this->quantity)('6')], 'six')->assertUnprocessable()
        ->assertExactJson([
            'message' => 'Line 1: at most 5 can still be credited.',
            'errors' => ['lines.0.quantity' => ['Line 1: at most 5 can still be credited.']],
        ]);
    ($this->credit)($invoice, [($this->amount)('50.01')], 'amount')->assertUnprocessable()
        ->assertJsonValidationErrors(['lines.0.amount' => 'Line 1: at most RM 50.00 before tax can still be credited.']);
    expect(($this->notes)())->toBe(1);

    ($this->credit)($invoice, [($this->quantity)('5')], 'rest')->assertCreated()->assertJsonPath('data.total_payable', '54.00');
    expect(($this->left)($invoice))->toBe([['line' => 1, 'quantity' => '0.0000', 'taxable' => '0.00', 'tax' => '0.00']]);
    ($this->credit)($invoice, [($this->quantity)('0.0001')], 'more')->assertUnprocessable();
    ($this->credit)($invoice, [($this->amount)('0.01')], 'cent')->assertUnprocessable();
});

test('names every line that goes over its limit, by its place in the request', function () {
    $invoice = ($this->valid)([[], []]);

    ($this->credit)($invoice, [($this->quantity)('6', line: 2), ($this->amount)('60', line: 1)])
        ->assertUnprocessable()->assertOnlyJsonValidationErrors([
            'lines.0.quantity' => 'Line 2: at most 5 can still be credited.',
            'lines.1.amount' => 'Line 1: at most RM 50.00 before tax can still be credited.',
        ]);
});

test('after an amount was credited, the units are worth less', function () {
    // 10 units of RM 10.00, made RM 30.00 cheaper: each is now worth RM 7.00.
    $invoice = ($this->valid)([['quantity' => '10']]);
    ($this->credit)($invoice, [($this->amount)('30')], 'cheaper')->assertCreated();

    $note = ($this->credit)($invoice, [($this->quantity)('4')], 'units')->assertCreated()->json('data');

    expect($note['lines'][0])->toMatchArray(['gross' => '40.00', 'discount' => '12.00', 'taxable' => '28.00', 'tax' => '2.24']);
    ($this->credit)($invoice, [($this->quantity)('6')], 'rest')->assertCreated();
    expect(($this->money)($invoice))->toMatchArray(['amount_credited' => '108.00', 'balance' => '0.00']);
});

test('shares the discount of a line', function () {
    // 4 units of RM 10.00 less RM 6.00, so RM 34.00.
    $invoice = ($this->valid)([['quantity' => '4', 'discount' => '6']]);

    ($this->credit)($invoice, [($this->quantity)('1')])->assertCreated()
        ->assertJsonPath('data.lines.0.gross', '10.00')->assertJsonPath('data.lines.0.discount', '1.50')
        ->assertJsonPath('data.lines.0.taxable', '8.50')->assertJsonPath('data.lines.0.tax', '0.68');
});

test('many small notes add up to exactly the original, whatever the rounding', function (string $quantity, string $price, string $discount, bool $fiveSen) {
    $invoice = ($this->valid)([['quantity' => $quantity, 'unit_price' => $price, 'discount' => $discount, 'product_id' => null]], ['round_to_five_sen' => $fiveSen]);

    for ($turn = 1; $turn <= (int) $quantity; $turn++) {
        ($this->credit)($invoice, [($this->quantity)('1')], "note-{$turn}")->assertCreated();
    }

    $sums = DB::table('sales_documents')->where('type', 'credit_note')
        ->selectRaw('SUM(total_excluding_tax) AS total_excluding_tax, SUM(total_tax) AS total_tax, SUM(total_payable) AS total_payable')->sole();
    expect((array) $sums)->toBe($invoice->only(['total_excluding_tax', 'total_tax', 'total_payable']))
        ->and(DB::table('sales_documents')->where('type', 'credit_note')->where('total_payable', '<', 0)->exists())->toBeFalse()
        ->and(($this->money)($invoice))->toBe(['payment_status' => 'credited', 'amount_paid' => '0.00', 'amount_credited' => $invoice->total_payable, 'balance' => '0.00', 'refund_due' => '0.00']);
})->with([
    'thirds' => ['3', '3.3333', '0', false],
    'sevenths of a discounted line' => ['7', '1.4999', '0.55', false],
    'tax below a sen each' => ['9', '0.05', '0', false],
    'rounded up to five sen' => ['3', '9.27', '0', true],
    'rounded down to five sen' => ['3', '9.25', '0', true],
]);

test('a note over almost everything never credits more than the rounded total', function () {
    // RM 100.02 rounded to RM 100.00, without tax.
    $none = taxRateIn($this->company, ['name' => 'Tax free', 'tax_type_code' => '06', 'percentage' => '0.00'])->id;
    $invoice = ($this->valid)([['quantity' => '1', 'unit_price' => '100.02', 'tax_rate_id' => $none]], ['round_to_five_sen' => true]);

    ($this->credit)($invoice, [($this->amount)('100.01')])->assertCreated()
        ->assertJsonPath('data.total_including_tax', '100.01')->assertJsonPath('data.rounding', '-0.01')->assertJsonPath('data.total_payable', '100.00');
    expect(($this->money)($invoice))->toMatchArray(['balance' => '0.00', 'refund_due' => '0.00']);
});

test('refuses a note without any value', function () {
    $invoice = ($this->valid)([['unit_price' => '0']]);

    ($this->credit)($invoice, [($this->quantity)('1')])->assertUnprocessable()->assertOnlyJsonValidationErrors('lines');
    expect(($this->notes)())->toBe(0);
});

/*
 * Balance
 */

test('lowers the balance, and shows a refund when more was paid', function () {
    $invoice = ($this->valid)();
    expect(($this->money)($invoice))->toBe(['payment_status' => 'unpaid', 'amount_paid' => '0.00', 'amount_credited' => '0.00', 'balance' => '54.00', 'refund_due' => '0.00']);

    ($this->credit)($invoice, [($this->quantity)('1')], 'a')->assertCreated();
    expect(($this->money)($invoice))->toBe(['payment_status' => 'unpaid', 'amount_paid' => '0.00', 'amount_credited' => '10.80', 'balance' => '43.20', 'refund_due' => '0.00']);

    ($this->pay)($invoice, '43.21')->assertUnprocessable();
    ($this->pay)($invoice, '43.20')->assertOk()->assertJsonPath('data.payment_status', 'paid');

    ($this->credit)($invoice, [($this->quantity)('2')], 'b')->assertCreated();
    expect(($this->money)($invoice))->toBe(['payment_status' => 'refund_due', 'amount_paid' => '43.20', 'amount_credited' => '32.40', 'balance' => '0.00', 'refund_due' => '21.60']);
    ($this->pay)($invoice, '0.01', 'pay-2')->assertUnprocessable()
        ->assertJsonPath('errors.amount.0', 'The amount cannot be more than the balance of RM 0.00.');
});

test('the invoice list counts the notes in the payment status', function () {
    $invoice = ($this->valid)();
    ($this->pay)($invoice, '54')->assertOk();
    $note = ($this->credit)($invoice, [($this->quantity)('1')])->assertCreated()->json('data.id');
    $status = fn (): string => $this->getJson("{$this->base}/invoices")->assertOk()->json('data.0.payment_status');

    expect($status())->toBe('refund_due');
    ($this->cancelNote)($note)->assertOk();
    expect($status())->toBe('paid');
});

test('the invoice shows its notes, and one that cannot be credited has nothing left to credit', function () {
    $invoice = ($this->valid)();
    $id = ($this->credit)($invoice, [($this->quantity)('1')])->assertCreated()->json('data.id');

    expect(($this->invoiceState)($invoice)['credit_notes'])->toBe([[
        'id' => $id, 'number' => 'CN-000001', 'status' => 'not_sent', 'issue_date' => '2026-12-27', 'total_payable' => '10.80',
    ]]);
    expect(($this->invoiceState)(issuedIn($this->company)))->toMatchArray(['credit_notes' => [], 'credit_left' => []]);
});

/*
 * Stock
 */

test('returns stock only for goods that came back', function () {
    $invoice = ($this->valid)([[], ['quantity' => '1']]);
    expect(($this->stock)())->toBe('4.0000');

    ($this->credit)($invoice, [($this->quantity)('2', true), ($this->quantity)('1', false, 2)])->assertCreated();

    expect(($this->stock)())->toBe('6.0000')
        ->and(DB::table('stock_movements')->where('reason', 'goods_returned')->sole())->toMatchObject([
            'quantity' => '2.0000', 'note' => 'CN-000001', 'user_id' => $this->user->id,
        ]);
});

test('adds up the returned goods of one product', function () {
    $invoice = ($this->valid)([['quantity' => '2'], ['quantity' => '3']]);

    ($this->credit)($invoice, [($this->quantity)('1', true), ($this->quantity)('2', true, 2)])->assertCreated();

    expect(($this->stock)())->toBe('8.0000')->and(DB::table('stock_movements')->where('reason', 'goods_returned')->count())->toBe(1);
});

test('returns no stock that the invoice never took', function () {
    DB::table('products')->where('id', $this->product->id)->update(['track_stock' => false]);
    $invoice = ($this->valid)();
    DB::table('products')->where('id', $this->product->id)->update(['track_stock' => true]);

    $note = ($this->credit)($invoice, [($this->quantity)('2', true)])->assertCreated()->json('data.id');
    expect(($this->stock)())->toBe('10.0000');
    ($this->cancelNote)($note)->assertOk();
    expect(($this->stock)())->toBe('10.0000');
});

test('returns stock after stock tracking was switched off', function () {
    $invoice = ($this->valid)();
    DB::table('products')->where('id', $this->product->id)->update(['track_stock' => false]);

    $note = ($this->credit)($invoice, [($this->quantity)('2', true)])->assertCreated()->json('data.id');
    expect(($this->stock)())->toBe('7.0000');
    ($this->cancelNote)($note)->assertOk();
    expect(($this->stock)())->toBe('5.0000');
});

test('goods that came back are not returned again when LHDN cancels the invoice', function () {
    $invoice = ($this->valid)();
    ($this->credit)($invoice, [($this->quantity)('2', true)], 'a')->assertCreated();
    ($this->credit)($invoice, [($this->quantity)('1', false)], 'b')->assertCreated();

    ($this->cancelOnLhdnWebsite)($invoice);

    expect(($this->stock)())->toBe('10.0000')
        ->and(DB::table('stock_movements')->where('reason', 'sale_cancelled')->sole()->quantity)->toBe('3.0000');
});

test('the reasons of a credit note cannot be used by hand', function (string $reason) {
    $this->postJson("{$this->base}/products/{$this->product->id}/stock-movements", ['reason' => $reason, 'quantity' => '1', 'note' => null])
        ->assertUnprocessable()->assertOnlyJsonValidationErrors('reason');
})->with(['goods_returned', 'return_cancelled']);

/*
 * Cancelling a note
 */

test('cancelling a note puts back the balance, the refund, the stock and what can be credited', function () {
    $invoice = ($this->valid)();
    ($this->pay)($invoice, '54')->assertOk();
    $before = [($this->money)($invoice), ($this->left)($invoice), ($this->stock)()];
    $note = ($this->credit)($invoice, [($this->quantity)('5', true)])->assertCreated()->json('data');
    expect([($this->money)($invoice)['refund_due'], ($this->left)($invoice)[0]['quantity'], ($this->stock)()])->toBe(['54.00', '0.0000', '10.0000']);

    $cancelled = ($this->cancelNote)($note['id'])->assertOk()->json('data');

    expect([($this->money)($invoice), ($this->left)($invoice), ($this->stock)()])->toBe($before)
        ->and($cancelled)->toMatchArray([
            ...$note, 'status' => 'cancelled', 'version' => 2, 'cancelled_at' => '2026-12-26T18:00:00.000000Z', 'cancel_reason' => 'Entered by mistake',
        ])
        ->and(($this->invoiceState)($invoice)['credit_notes'][0])->toMatchArray(['number' => 'CN-000001', 'status' => 'cancelled'])
        ->and(DB::table('stock_movements')->where('reason', 'return_cancelled')->sole())->toMatchObject(['quantity' => '-5.0000', 'note' => 'CN-000001', 'user_id' => $this->user->id]);
    $this->assertDatabaseHas('audit_logs', ['action' => 'cancelled', 'subject_type' => 'credit_note', 'subject_id' => $note['id']]);

    // Everything can be credited and returned again.
    ($this->credit)($invoice, [($this->quantity)('5', true)], 'again')->assertCreated();
    expect(($this->stock)())->toBe('10.0000');
});

test('cancelling one note leaves the others', function () {
    $invoice = ($this->valid)();
    $first = ($this->credit)($invoice, [($this->quantity)('2', true)], 'a')->assertCreated()->json('data.id');
    ($this->credit)($invoice, [($this->quantity)('1', true)], 'b')->assertCreated();

    ($this->cancelNote)($first)->assertOk();

    expect(($this->stock)())->toBe('6.0000')
        ->and(($this->money)($invoice))->toMatchArray(['amount_credited' => '10.80', 'balance' => '43.20'])
        ->and(($this->left)($invoice)[0]['quantity'])->toBe('4.0000');
});

test('the number of a cancelled note is never used again', function () {
    $invoice = ($this->valid)();
    $id = ($this->credit)($invoice, [($this->quantity)('1')], 'a')->assertCreated()->json('data.id');
    ($this->cancelNote)($id)->assertOk();

    ($this->credit)($invoice, [($this->quantity)('1')], 'b')->assertCreated()->assertJsonPath('data.number', 'CN-000002');
    $this->getJson("{$this->base}/credit-notes/{$id}")->assertOk()->assertJsonPath('data.number', 'CN-000001');
    // Nor does the old request make a new one.
    ($this->credit)($invoice, [($this->quantity)('1')], 'a')->assertOk()->assertJsonPath('data.status', 'cancelled');
});

test('cancelling twice changes things once', function () {
    $id = ($this->credit)(($this->valid)(), [($this->quantity)('2', true)])->assertCreated()->json('data.id');

    ($this->cancelNote)($id)->assertOk();
    ($this->cancelNote)($id, 'Another reason')->assertOk()->assertJsonPath('data.cancel_reason', 'Entered by mistake');

    expect(($this->stock)())->toBe('5.0000')->and(DB::table('audit_logs')->where('subject_id', $id)->where('action', 'cancelled')->count())->toBe(1);
});

test('cancelling needs a reason', function (mixed $reason) {
    $id = ($this->credit)(($this->valid)(), [($this->quantity)('2')])->assertCreated()->json('data.id');

    ($this->cancelNote)($id, $reason)->assertUnprocessable()->assertOnlyJsonValidationErrors('reason');
})->with([null, '', str_repeat('a', 301)]);

test('refuses to cancel a note when the returned goods were sold again, and changes nothing', function () {
    $invoice = ($this->valid)();
    $note = ($this->credit)($invoice, [($this->quantity)('5', true)])->assertCreated()->json('data');
    ($this->moveStock)(StockReason::Sale, '8', 'INV-999999');
    $before = [($this->money)($invoice), ($this->left)($invoice), DB::table('stock_movements')->count(), DB::table('audit_logs')->count()];

    ($this->cancelNote)($note['id'])->assertConflict()->assertExactJson([
        'message' => 'This credit note cannot be cancelled, because its returned goods are no longer in stock. Network cable (CBL-001): 5 came back, and the current level is 2. Add stock or do a stocktake, and then try again.',
        'reason' => 'not_enough_stock',
    ]);

    expect([($this->money)($invoice), ($this->left)($invoice), DB::table('stock_movements')->count(), DB::table('audit_logs')->count()])->toBe($before)
        ->and(($this->stock)())->toBe('2.0000');
    $this->getJson("{$this->base}/credit-notes/{$note['id']}")->assertJsonPath('data.status', 'not_sent');

    ($this->moveStock)(StockReason::Receipt, '3');
    ($this->cancelNote)($note['id'])->assertOk();
    expect(($this->stock)())->toBe('0.0000');
});

test('names every product that is short, and takes back none of the others', function () {
    $second = productIn($this->company, ['sku' => 'PLG-002', 'name' => 'Plug', 'track_stock' => true]);
    $plenty = productIn($this->company, ['sku' => 'BOX-003', 'name' => 'Box', 'track_stock' => true]);
    foreach ([$second, $plenty] as $product) {
        currentCompany()->runFor($this->company, fn () => app(ChangeStock::class)->handle($product, StockReason::OpeningBalance, '1', note: null, user: null));
    }
    $invoice = ($this->valid)([[], ['product_id' => $second->id, 'quantity' => '1'], ['product_id' => $plenty->id, 'quantity' => '1']]);
    $note = ($this->credit)($invoice, [($this->quantity)('5', true), ($this->quantity)('1', true, 2), ($this->quantity)('1', true, 3)])->assertCreated()->json('data.id');
    ($this->moveStock)(StockReason::Damage, '10');
    currentCompany()->runFor($this->company, fn () => app(ChangeStock::class)->handle($second, StockReason::Damage, '1', note: null, user: null));

    $message = ($this->cancelNote)($note)->assertConflict()->json('message');

    expect($message)->toContain('Network cable (CBL-001)')->toContain('Plug (PLG-002)')->not->toContain('BOX-003')
        ->and(DB::table('stock_levels')->where('product_id', $plenty->id)->value('quantity'))->toBe('1.0000');
});

test('goes below zero when the company allows negative stock', function () {
    $this->company->forceFill(['allow_negative_stock' => true])->save();
    $id = ($this->credit)(($this->valid)(), [($this->quantity)('5', true)])->assertCreated()->json('data.id');
    ($this->moveStock)(StockReason::Sale, '8', 'INV-999999');

    ($this->cancelNote)($id)->assertOk();
    expect(($this->stock)())->toBe('-3.0000');
});

test('cancelling a note takes no stock once the invoice is cancelled', function () {
    $invoice = ($this->valid)();
    $id = ($this->credit)($invoice, [($this->quantity)('2', true)])->assertCreated()->json('data.id');
    ($this->cancelOnLhdnWebsite)($invoice);
    expect(($this->stock)())->toBe('10.0000');

    ($this->cancelNote)($id)->assertOk()->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.invoice.status', 'cancelled');
    expect(($this->stock)())->toBe('10.0000');
});

/*
 * Cancelling the invoice
 */

test('T-20: an invoice with an active credit note cannot be cancelled', function () {
    $invoice = ($this->valid)();
    currentCompany()->runFor($this->company, fn () => MyInvoisConnection::factory()->create());
    $id = ($this->credit)($invoice, [($this->quantity)('2')])->assertCreated()->json('data.id');

    $this->postJson("{$this->base}/invoices/{$invoice->id}/cancel", ['reason' => 'Wrong buyer'])->assertConflict()
        ->assertExactJson(['message' => 'This invoice has a credit note. Cancel CN-000001 first, and then cancel the invoice.']);
    Http::assertNothingSent();
    expect(($this->invoiceState)($invoice))->toMatchArray(['status' => 'valid'])
        ->and(DB::table('sales_documents')->where('id', $invoice->id)->value('cancel_requested_at'))->toBeNull();

    Http::fake(['*/connect/token' => Http::response(['access_token' => 't', 'expires_in' => 3600]), '*/state' => Http::response(['uuid' => 'DOCUMENT1', 'status' => 'Cancelled'])]);
    ($this->cancelNote)($id)->assertOk();
    $this->postJson("{$this->base}/invoices/{$invoice->id}/cancel", ['reason' => 'Wrong buyer'])->assertOk()->assertJsonPath('data.status', 'cancelled');
    expect(($this->stock)())->toBe('10.0000');
});

/*
 * Apart from invoices
 */

test('a note is never treated as an invoice', function () {
    $invoice = ($this->valid)();
    $id = ($this->credit)($invoice, [($this->quantity)('1')])->assertCreated()->json('data.id');
    $url = "{$this->base}/invoices/{$id}";
    $payment = ['amount' => '1', 'paid_on' => '2026-12-27', 'method' => '03', 'reference' => null];

    $this->getJson("{$this->base}/invoices")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $invoice->id);
    $this->getJson("{$this->base}/invoices?search=CN-000001")->assertOk()->assertJsonCount(0, 'data');
    foreach (['', '/pdf', '/unprintable-text'] as $path) {
        $this->getJson("{$url}{$path}")->assertNotFound();
    }
    foreach (['duplicate', 'issue', 'send', 'check', 'cancel', 'payments', 'correction', 'credit-notes'] as $action) {
        $this->postJson("{$url}/{$action}", [...$payment, 'reason' => 'x', 'version' => 2], ['Idempotency-Key' => 'x'])->assertNotFound();
    }
    $this->deleteJson($url, ['version' => 2])->assertNotFound();
    // An invoice is no note either.
    $this->getJson("{$this->base}/credit-notes/{$invoice->id}")->assertNotFound();
    ($this->cancelNote)($invoice->id)->assertNotFound();
});

test('nothing sends a note to LHDN, not even the watchdog', function () {
    Queue::fake();
    currentCompany()->runFor($this->company, fn () => MyInvoisConnection::factory()->create());
    $invoice = ($this->valid)();
    $jobs = fn (): int => array_sum(array_map(count(...), Queue::pushedJobs()));
    // The one of the invoice itself.
    expect($jobs())->toBe(1);
    $id = ($this->credit)($invoice, [($this->quantity)('1')])->assertCreated()->json('data.id');
    // Even if it looked like a lost invoice.
    DB::table('sales_documents')->where('id', $id)->update(['status' => 'queued', 'queued_at' => now()->subHour()]);

    $this->artisan('myinvois:resume-lost-jobs')->assertSuccessful();

    expect($jobs())->toBe(1);
    $this->getJson("{$this->base}/invoices?status=needs_attention")->assertOk()->assertJsonCount(0, 'data');
});

test('a note and its lines are never changed or deleted', function (Closure $change) {
    $id = ($this->credit)(($this->valid)(), [($this->quantity)('1')])->assertCreated()->json('data.id');

    expect(fn () => currentCompany()->runFor($this->company, fn () => $change(CreditNote::query()->findOrFail($id))))->toThrow(LogicException::class);
})->with([
    'total' => [fn (CreditNote $note) => $note->forceFill(['total_payable' => '1'])->save()],
    'reason' => [fn (CreditNote $note) => $note->forceFill(['note_reason' => 'x'])->save()],
    'delete' => [fn (CreditNote $note) => $note->delete()],
    'line' => [fn (CreditNote $note) => $note->lines->first()->forceFill(['quantity' => '9'])->save()],
    'delete a line' => [fn (CreditNote $note) => $note->lines->first()->delete()],
]);

test('T-25: another company cannot see, create or cancel a note', function () {
    $invoice = ($this->valid)();
    $id = ($this->credit)($invoice, [($this->quantity)('1')])->assertCreated()->json('data.id');
    $other = Company::factory()->create(COMPANY_DETAILS);
    $this->user->companies()->attach($other, ['role' => CompanyRole::Owner]);
    $base = "/api/companies/{$other->id}";

    $this->getJson("{$base}/credit-notes/{$id}")->assertNotFound();
    $this->postJson("{$base}/credit-notes/{$id}/cancel", ['reason' => 'x'])->assertNotFound();
    $this->postJson("{$base}/invoices/{$invoice->id}/credit-notes", ['reason' => 'x', 'lines' => [($this->quantity)('1')]], ['Idempotency-Key' => 'x'])->assertNotFound();
});

test('leaves out the ID of the buyer when it is a person', function () {
    $invoice = ($this->valid)();

    $body = ($this->credit)($invoice, [($this->quantity)('1')])->assertCreated()->getContent();

    expect($body)->not->toContain(CUSTOMER_DETAILS['id_value'])->not->toContain('id_type');
});

/*
 * Preview
 */

test('a preview shows the amounts and saves nothing', function () {
    $invoice = ($this->valid)();
    $lines = [($this->quantity)('2', true)];

    $preview = $this->postJson("{$this->base}/invoices/{$invoice->id}/credit-notes/preview", ['lines' => $lines])->assertOk()->json('data');

    expect($preview)->toBe([
        'lines' => [['line' => 1, 'taxable' => '20.00', 'tax' => '1.60', 'total' => '21.60']],
        'total_excluding_tax' => '20.00', 'total_tax' => '1.60', 'total_including_tax' => '21.60', 'rounding' => '0.00', 'total_payable' => '21.60',
    ])->and(($this->notes)())->toBe(0)->and(($this->stock)())->toBe('5.0000')
        ->and(DB::table('document_sequences')->where('document_type', 'credit_note')->exists())->toBeFalse();
    ($this->credit)($invoice, $lines)->assertCreated()->assertJsonPath('data.total_payable', $preview['total_payable']);
    $this->postJson("{$this->base}/invoices/{$invoice->id}/credit-notes/preview", ['lines' => [($this->quantity)('4')]])
        ->assertUnprocessable()->assertOnlyJsonValidationErrors('lines.0.quantity');
});
