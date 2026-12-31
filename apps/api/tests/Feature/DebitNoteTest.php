<?php

use App\Actions\ChangeStock;
use App\Actions\FinishCancellation;
use App\Auth\DevelopmentActor;
use App\Enums\CompanyRole;
use App\Enums\StockReason;
use App\Jobs\SubmitInvoice;
use App\Models\Company;
use App\Models\DebitNote;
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
    currentCompany()->runFor($this->company, fn () => MyInvoisConnection::factory()->create());
    // NoteSubmissionTest is about sending notes to LHDN.
    Queue::fake([SubmitInvoice::class]);
    $this->base = "/api/companies/{$this->company->id}";

    $this->product = productIn($this->company, ['sku' => 'CBL-001', 'name' => 'Network cable', 'track_stock' => true]);
    currentCompany()->runFor($this->company, fn () => app(ChangeStock::class)
        ->handle($this->product, StockReason::OpeningBalance, '10', note: null, user: null));
    $this->rate = taxRateIn($this->company, ['name' => 'Service tax', 'tax_type_code' => '02', 'percentage' => '8.00']);

    $this->line = fn (array $changes = []): array => [
        'product_id' => $this->product->id, 'description' => 'Network cable', 'classification_code' => '022', 'unit_code' => 'MTR',
        'quantity' => '5', 'unit_price' => '10', 'discount' => '0', 'tax_rate_id' => $this->rate->id, ...$changes,
    ];
    // By default 5 units of RM 10.00 with 8% tax, so RM 54.00.
    $this->valid = fn (array $lines = [[]], array $changes = []): SalesDocument => validIn($this->company, changes: [
        'lines' => array_map($this->line, $lines), ...$changes,
    ]);

    $this->amount = fn (string $amount, int $line = 1): array => ['line' => $line, 'amount' => $amount];
    $this->quantity = fn (string $quantity, bool $returned = false): array => ['line' => 1, 'quantity' => $quantity, 'goods_returned' => $returned];
    $this->issue = fn (string $kind, SalesDocument $invoice, array $lines, string $key, mixed $reason): TestResponse => $this
        ->postJson("{$this->base}/invoices/{$invoice->id}/{$kind}", ['reason' => $reason, 'lines' => $lines], ['Idempotency-Key' => $key]);
    $this->debit = fn (SalesDocument $invoice, array $lines, string $key = 'debit-1', mixed $reason = 'Price was too low'): TestResponse => ($this->issue)('debit-notes', $invoice, $lines, $key, $reason);
    $this->credit = fn (SalesDocument $invoice, array $lines, string $key = 'credit-1'): TestResponse => ($this->issue)('credit-notes', $invoice, $lines, $key, 'Damaged');
    $this->cancelDebit = function (string $id, mixed $reason = 'Entered by mistake'): TestResponse {
        letLhdnRefuse($id);

        return $this->postJson("{$this->base}/debit-notes/{$id}/cancel", ['reason' => $reason]);
    };
    $this->cancelCredit = function (string $id): TestResponse {
        letLhdnRefuse($id);

        return $this->postJson("{$this->base}/credit-notes/{$id}/cancel", ['reason' => 'Entered by mistake']);
    };
    $this->pay = fn (SalesDocument $invoice, string $amount, string $key = 'pay-1'): TestResponse => $this->postJson(
        "{$this->base}/invoices/{$invoice->id}/payments",
        ['amount' => $amount, 'paid_on' => '2026-12-27', 'method' => '03', 'reference' => null],
        ['Idempotency-Key' => $key],
    );
    $this->invoiceState = fn (SalesDocument $invoice): array => $this->getJson("{$this->base}/invoices/{$invoice->id}")->assertOk()->json('data');
    // The status, the balance and the refund due.
    $this->owed = fn (SalesDocument $invoice): array => array_values(collect(($this->invoiceState)($invoice))->only(['payment_status', 'balance', 'refund_due'])->all());
    $this->left = fn (SalesDocument $invoice): array => ($this->invoiceState)($invoice)['credit_left'];
    $this->stock = fn (): string => DB::table('stock_levels')->where('product_id', $this->product->id)->value('quantity');
    $this->debits = fn (): int => DB::table('sales_documents')->where('type', 'debit_note')->count();
    $this->cancelOnLhdnWebsite = fn (SalesDocument $invoice) => currentCompany()->runFor(
        $this->company, fn () => app(FinishCancellation::class)->handle($invoice, 'At LHDN', now(), null),
    );
});

/*
 * Creating
 */

test('debits an amount before tax with the tax of the original line, under a number of its own', function () {
    $invoice = ($this->valid)();
    // Today's rates and details no longer matter.
    DB::table('tax_rates')->where('id', $this->rate->id)->update(['percentage' => '10.00', 'name' => 'New tax']);
    DB::table('customers')->update(['name' => 'New name']);
    DB::table('companies')->update(['name' => 'New company']);

    $note = ($this->debit)($invoice, [($this->amount)('12.50')])->assertCreated()->json('data');

    expect($note)->toMatchArray([
        'number' => 'DN-000001', 'status' => 'queued', 'reason' => 'Price was too low', 'issue_date' => '2026-12-27',
        'customer_name' => 'Kedai Maju',
        'invoice' => ['id' => $invoice->id, 'number' => $invoice->number, 'status' => 'valid'],
        'tax_subtotals' => [['tax_type_code' => '02', 'taxable' => '12.50', 'tax' => '1.00']],
        'total_excluding_tax' => '12.50', 'total_tax' => '1.00', 'total_including_tax' => '13.50', 'rounding' => '0.00',
        'total_payable' => '13.50', 'cancelled_at' => null, 'cancel_reason' => null,
    ])->and($note['seller']['name'])->toBe('Syarikat Contoh Sdn. Bhd.')
        ->and($note['lines'])->toHaveCount(1)
        ->and($note['lines'][0])->toMatchArray([
            'original_line' => 1, 'description' => 'Network cable', 'quantity' => '1.0000', 'unit_code' => 'C62',
            'unit_price' => '12.5000', 'discount' => '0.00', 'tax_name' => 'Service tax', 'tax_type_code' => '02', 'tax_percentage' => '8.00',
            'gross' => '12.50', 'taxable' => '12.50', 'tax' => '1.00', 'total' => '13.50',
        ]);
    $this->getJson("{$this->base}/debit-notes/{$note['id']}")->assertOk()->assertExactJson(['data' => $note]);
    $this->assertDatabaseHas('audit_logs', ['action' => 'issued', 'subject_type' => 'debit_note', 'subject_id' => $note['id'], 'user_id' => $this->user->id]);
});

test('debits several lines in one note, in the order of the invoice, each with its own tax', function () {
    $exempt = taxRateIn($this->company, ['name' => 'Exempt', 'tax_type_code' => 'E', 'percentage' => '0.00', 'is_exempt' => true, 'exemption_reason' => 'Order 2018']);
    $invoice = ($this->valid)([[], ['product_id' => null, 'description' => 'Installation', 'tax_rate_id' => $exempt->id]]);

    $note = ($this->debit)($invoice, [($this->amount)('100', 2), ($this->amount)('10')])->assertCreated()->json('data');

    expect(array_column($note['lines'], 'original_line'))->toBe([1, 2])
        ->and(array_column($note['lines'], 'tax'))->toBe(['0.80', '0.00'])
        ->and($note['lines'][1]['tax_exemption_reason'])->toBe('Order 2018')
        ->and($note['total_payable'])->toBe('110.80');
});

test('has no upper limit but what can be saved', function () {
    $invoice = ($this->valid)([[], []]);

    ($this->debit)($invoice, [($this->amount)('99999999999.99')], 'large')->assertCreated()->assertJsonPath('data.total_payable', '107999999999.99');
    ($this->debit)($invoice, [($this->amount)('100000000000.00')], 'larger')->assertUnprocessable()->assertOnlyJsonValidationErrors('lines.0.amount');
    expect(($this->debits)())->toBe(1);
});

test('refuses a total that cannot be saved', function () {
    $invoice = ($this->valid)(array_fill(0, 100, ['quantity' => '1', 'product_id' => null]));

    ($this->debit)($invoice, array_map(fn (int $line): array => ($this->amount)('99999999999.99', $line), range(1, 100)))
        ->assertUnprocessable()->assertOnlyJsonValidationErrors(['lines' => 'The total of this debit note is too large.']);
});

test('never changes the stock', function () {
    $invoice = ($this->valid)();
    $before = [($this->stock)(), DB::table('stock_movements')->count()];

    $id = ($this->debit)($invoice, [($this->amount)('10')])->assertCreated()->json('data.id');
    ($this->cancelDebit)($id)->assertOk();

    expect([($this->stock)(), DB::table('stock_movements')->count()])->toBe($before);
});

test('each kind of document counts separately', function () {
    $invoice = ($this->valid)();
    ($this->credit)($invoice, [($this->amount)('1')])->assertCreated()->assertJsonPath('data.number', 'CN-000001');
    ($this->debit)($invoice, [($this->amount)('1')], 'a')->assertCreated()->assertJsonPath('data.number', 'DN-000001');
    ($this->debit)($invoice, [($this->amount)('1')], 'b')->assertCreated()->assertJsonPath('data.number', 'DN-000002');

    expect(issuedIn($this->company)->number)->toBe('INV-000002');
});

test('uses its own prefix, and refuses one that another kind uses', function (string $taken) {
    $invoice = ($this->valid)();
    config(['invoicing.debit_note_number_prefix' => 'DEBIT']);
    ($this->debit)($invoice, [($this->amount)('1')])->assertCreated()->assertJsonPath('data.number', 'DEBIT-000001');

    config(['invoicing.debit_note_number_prefix' => $taken]);
    ($this->debit)($invoice, [($this->amount)('1')], 'debit-2')->assertServerError();
    expect(($this->debits)())->toBe(1);
})->with(['inv', 'cn']);

test('"artisan serve" passes its number prefix on', function () {
    expect(ServeCommand::$passthroughVariables)->toContain('DEBIT_NOTE_NUMBER_PREFIX');
});

test('the same request again returns the same note', function () {
    $invoice = ($this->valid)([[], []]);
    $first = ($this->debit)($invoice, [($this->amount)('2'), ($this->amount)('3', 2)])->assertCreated();
    $again = ($this->debit)($invoice, [($this->amount)('3.00', 2), ($this->amount)('2.0')])->assertOk();

    expect($again->json())->toBe($first->json())->and(($this->debits)())->toBe(1);
});

test('refuses a key that was used for something else', function (Closure $request) {
    $invoice = ($this->valid)([[], []]);
    $other = validIn($this->company, ['document_uuid' => 'DOCUMENT2']);
    ($this->debit)($invoice, [($this->amount)('2')])->assertCreated();
    ($this->credit)($invoice, [($this->amount)('2')])->assertCreated();

    $request->call($this, $invoice, $other)->assertConflict()->assertJsonPath('reason', 'key_used');
    expect(DB::table('sales_documents')->where('type', '!=', 'invoice')->count())->toBe(2);
})->with([
    'another amount' => [fn ($invoice, $other) => ($this->debit)($invoice, [($this->amount)('3')])],
    'another line' => [fn ($invoice, $other) => ($this->debit)($invoice, [($this->amount)('2', 2)])],
    'one more line' => [fn ($invoice, $other) => ($this->debit)($invoice, [($this->amount)('2'), ($this->amount)('2', 2)])],
    'another reason' => [fn ($invoice, $other) => ($this->debit)($invoice, [($this->amount)('2')], reason: 'Other')],
    'another invoice' => [fn ($invoice, $other) => ($this->debit)($other, [($this->amount)('2')])],
    'the key of a credit note' => [fn ($invoice, $other) => ($this->debit)($invoice, [($this->amount)('2')], 'credit-1')],
    'a credit note with the key of a debit note' => [fn ($invoice, $other) => ($this->credit)($invoice, [($this->amount)('2')], 'debit-1')],
]);

test('refuses invalid input', function (array $body, string|array $field) {
    $invoice = ($this->valid)();

    $this->postJson("{$this->base}/invoices/{$invoice->id}/debit-notes", ['reason' => 'Too low', 'lines' => [($this->amount)('1')], ...$body], ['Idempotency-Key' => 'k'])
        ->assertUnprocessable()->assertOnlyJsonValidationErrors($field);
    expect(($this->debits)())->toBe(0);
})->with([
    'no reason' => [['reason' => ''], 'reason'],
    'long reason' => [['reason' => str_repeat('a', 301)], 'reason'],
    'no lines' => [['lines' => []], 'lines'],
    'unknown line' => [['lines' => [['line' => 2, 'amount' => '1']]], ['lines.0.line' => 'This invoice has no such line.']],
    'the same line twice' => [['lines' => [['line' => 1, 'amount' => '1'], ['line' => 1, 'amount' => '1']]], ['lines.0.line', 'lines.1.line']],
    'no amount' => [['lines' => [['line' => 1]]], 'lines.0.amount'],
    'zero' => [['lines' => [['line' => 1, 'amount' => '0.00']]], ['lines.0.amount' => 'The amount must be more than zero.']],
    'negative' => [['lines' => [['line' => 1, 'amount' => '-1']]], 'lines.0.amount'],
    'three decimals' => [['lines' => [['line' => 1, 'amount' => '1.005']]], 'lines.0.amount'],
    'a JSON number' => [['lines' => [['line' => 1, 'amount' => 1]]], 'lines.0.amount'],
    'a quantity' => [['lines' => [['line' => 1, 'amount' => '1', 'quantity' => '1']]], 'lines.0.quantity'],
    'unknown field' => [['number' => 'DN-9'], 'number'],
]);

test('needs an Idempotency-Key', function () {
    $invoice = ($this->valid)();

    $this->postJson("{$this->base}/invoices/{$invoice->id}/debit-notes", ['reason' => 'x', 'lines' => [($this->amount)('1')]])
        ->assertUnprocessable()->assertOnlyJsonValidationErrors('idempotency_key');
});

test('T-21: refuses a debit note for an invoice that is not valid', function (string $status) {
    $invoice = ($this->valid)();
    DB::table('sales_documents')->where('id', $invoice->id)->update([
        'status' => $status, 'number' => $status === 'draft' ? null : $invoice->number, 'cancelled_at' => $status === 'cancelled' ? now() : null,
    ]);

    ($this->debit)($invoice, [($this->amount)('1')])->assertConflict()->assertExactJson([
        'message' => 'Only an invoice that LHDN found valid can have a debit note.', 'reason' => 'not_valid',
    ]);
    $this->postJson("{$this->base}/invoices/{$invoice->id}/debit-notes/preview", ['lines' => [($this->amount)('1')]])->assertConflict();
    expect(($this->debits)())->toBe(0)->and(DB::table('document_sequences')->where('document_type', 'debit_note')->exists())->toBeFalse();
})->with(['draft', 'queued', 'needs_reconciliation', 'submitted', 'invalid', 'rejected', 'cancelled']);

test('refuses a debit note while LHDN is asked to cancel the invoice', function () {
    $invoice = ($this->valid)();
    DB::table('sales_documents')->where('id', $invoice->id)->update(['cancel_requested_at' => now()]);

    ($this->debit)($invoice, [($this->amount)('1')])->assertConflict()->assertJsonPath('reason', 'being_cancelled')
        ->assertJsonPath('message', 'LHDN was asked to cancel this invoice, so it cannot have a debit note. Check its status first.');
});

test('a preview shows the amounts and saves nothing', function () {
    $invoice = ($this->valid)();
    $lines = [($this->amount)('20')];

    $preview = $this->postJson("{$this->base}/invoices/{$invoice->id}/debit-notes/preview", ['lines' => $lines])->assertOk()->json('data');

    expect($preview)->toBe([
        'lines' => [['line' => 1, 'taxable' => '20.00', 'tax' => '1.60', 'total' => '21.60']],
        'total_excluding_tax' => '20.00', 'total_tax' => '1.60', 'total_including_tax' => '21.60', 'rounding' => '0.00', 'total_payable' => '21.60',
    ])->and(($this->debits)())->toBe(0)->and(DB::table('document_sequences')->where('document_type', 'debit_note')->exists())->toBeFalse();
    ($this->debit)($invoice, $lines)->assertCreated()->assertJsonPath('data.total_payable', $preview['total_payable']);
});

/*
 * With payments, refunds and credit notes. The owed amounts are the status, the balance and the refund due.
 */

test('a debit note raises the balance, which can then be paid', function () {
    $invoice = ($this->valid)();
    ($this->debit)($invoice, [($this->amount)('10')])->assertCreated();
    expect(($this->invoiceState)($invoice))->toMatchArray([
        'payment_status' => 'unpaid', 'total_payable' => '54.00', 'amount_debited' => '10.80', 'amount_credited' => '0.00', 'balance' => '64.80', 'refund_due' => '0.00',
    ]);

    ($this->pay)($invoice, '64.81')->assertUnprocessable()->assertJsonPath('errors.amount.0', 'The amount cannot be more than the balance of RM 64.80.');
    ($this->pay)($invoice, '64.80')->assertOk();
    expect(($this->owed)($invoice))->toBe(['paid', '0.00', '0.00']);
});

test('a paid invoice becomes partially paid, and takes another payment', function () {
    $invoice = ($this->valid)();
    ($this->pay)($invoice, '54')->assertOk();

    ($this->debit)($invoice, [($this->amount)('10')])->assertCreated();
    expect(($this->owed)($invoice))->toBe(['partial', '10.80', '0.00']);

    ($this->pay)($invoice, '10.80', 'pay-2')->assertOk();
    expect(($this->owed)($invoice))->toBe(['paid', '0.00', '0.00']);
});

test('a debit note uses up a refund first, and only the rest is owed', function () {
    $invoice = ($this->valid)();
    ($this->pay)($invoice, '54')->assertOk();
    ($this->credit)($invoice, [($this->amount)('20')])->assertCreated();
    expect(($this->owed)($invoice))->toBe(['refund_due', '0.00', '21.60']);

    ($this->debit)($invoice, [($this->amount)('5')], 'small')->assertCreated();
    expect(($this->owed)($invoice))->toBe(['refund_due', '0.00', '16.20']);

    ($this->debit)($invoice, [($this->amount)('25')], 'large')->assertCreated();
    expect(($this->owed)($invoice))->toBe(['partial', '10.80', '0.00']);
});

test('cancelling a debit note that was paid makes a refund due', function () {
    $invoice = ($this->valid)();
    $id = ($this->debit)($invoice, [($this->amount)('10')])->assertCreated()->json('data.id');
    ($this->pay)($invoice, '64.80')->assertOk();

    ($this->cancelDebit)($id)->assertOk();
    expect(($this->owed)($invoice))->toBe(['refund_due', '0.00', '10.80']);
});

test('a fully credited invoice is owed again after a debit note', function () {
    $invoice = ($this->valid)();
    ($this->credit)($invoice, [($this->quantity)('5')])->assertCreated();
    expect(($this->owed)($invoice))->toBe(['credited', '0.00', '0.00']);

    ($this->debit)($invoice, [($this->amount)('10')])->assertCreated();
    expect(($this->owed)($invoice))->toBe(['unpaid', '10.80', '0.00'])
        // No goods are left, so only the amount can be credited.
        ->and(($this->left)($invoice))->toBe([['line' => 1, 'quantity' => '0.0000', 'taxable' => '10.00', 'tax' => '0.80']]);
    ($this->credit)($invoice, [($this->amount)('10')], 'credit-2')->assertCreated();
    expect(($this->owed)($invoice))->toBe(['credited', '0.00', '0.00']);
});

test('the invoice list counts debit notes in the payment status', function () {
    $invoice = ($this->valid)();
    ($this->pay)($invoice, '54')->assertOk();
    $status = fn (): string => $this->getJson("{$this->base}/invoices")->assertOk()->json('data.0.payment_status');
    expect($status())->toBe('paid');

    $id = ($this->debit)($invoice, [($this->amount)('10')])->assertCreated()->json('data.id');
    expect($status())->toBe('partial');
    ($this->cancelDebit)($id)->assertOk();
    expect($status())->toBe('paid');
});

test('what was debited can be credited too, and not a sen more', function () {
    $invoice = ($this->valid)();
    ($this->debit)($invoice, [($this->amount)('10')])->assertCreated();
    expect(($this->left)($invoice))->toBe([['line' => 1, 'quantity' => '5.0000', 'taxable' => '60.00', 'tax' => '4.80']]);

    ($this->credit)($invoice, [($this->amount)('60.01')], 'too-much')->assertUnprocessable()
        ->assertJsonPath('errors', ['lines.0.amount' => ['Line 1: at most RM 60.00 before tax can still be credited.']]);
    ($this->credit)($invoice, [($this->amount)('60')])->assertCreated()->assertJsonPath('data.total_payable', '64.80');
    expect(($this->owed)($invoice))->toBe(['credited', '0.00', '0.00']);
});

test('after a debit note the units are worth more, and the printed price fits', function () {
    // 5 units of RM 10.00, made RM 10.00 dearer: each is now worth RM 12.00.
    $invoice = ($this->valid)();
    ($this->debit)($invoice, [($this->amount)('10')])->assertCreated();

    ($this->credit)($invoice, [($this->quantity)('2', true)])->assertCreated()
        ->assertJsonPath('data.lines.0.unit_price', '12.0000')->assertJsonPath('data.lines.0.gross', '24.00')
        ->assertJsonPath('data.lines.0.discount', '0.00')->assertJsonPath('data.lines.0.taxable', '24.00')->assertJsonPath('data.lines.0.tax', '1.92');
    ($this->credit)($invoice, [($this->quantity)('3', true)], 'rest')->assertCreated();

    expect(($this->owed)($invoice))->toBe(['credited', '0.00', '0.00'])->and(($this->stock)())->toBe('10.0000');
});

test('credit notes add up to exactly the invoice and its debit notes, whatever the rounding', function (string $price, string $debit, bool $fiveSen) {
    $invoice = ($this->valid)([['quantity' => '7', 'unit_price' => $price, 'product_id' => null]], ['round_to_five_sen' => $fiveSen]);
    ($this->debit)($invoice, [($this->amount)($debit)])->assertCreated();

    for ($turn = 1; $turn <= 7; $turn++) {
        ($this->credit)($invoice, [($this->quantity)('1')], "credit-{$turn}")->assertCreated();
    }

    expect(($this->owed)($invoice))->toBe(['credited', '0.00', '0.00'])
        ->and(($this->left)($invoice))->toBe([['line' => 1, 'quantity' => '0.0000', 'taxable' => '0.00', 'tax' => '0.00']]);
})->with([
    'sevenths' => ['1.4999', '3.33', false],
    'tax below a sen' => ['0.05', '0.05', false],
    'rounded to five sen' => ['9.27', '0.01', true],
]);

/*
 * Cancelling a debit note
 */

test('cancelling a debit note puts back the balance and what can be credited, and keeps the number', function () {
    $invoice = ($this->valid)();
    $before = [($this->owed)($invoice), ($this->left)($invoice)];
    $note = ($this->debit)($invoice, [($this->amount)('10')])->assertCreated()->json('data');

    $cancelled = ($this->cancelDebit)($note['id'])->assertOk()->json('data');

    expect([($this->owed)($invoice), ($this->left)($invoice)])->toBe($before)
        ->and($cancelled)->toMatchArray([
            ...$note, 'status' => 'cancelled', 'version' => 2, 'cancelled_at' => '2026-12-26T18:00:00.000000Z', 'cancel_reason' => 'Entered by mistake',
        ])
        ->and(($this->invoiceState)($invoice)['debit_notes'])->toBe([[
            'id' => $note['id'], 'number' => 'DN-000001', 'status' => 'cancelled', 'issue_date' => '2026-12-27', 'total_payable' => '10.80',
        ]]);
    ($this->debit)($invoice, [($this->amount)('10')], 'again')->assertCreated()->assertJsonPath('data.number', 'DN-000002');
});

test('cancelling twice changes things once', function () {
    $id = ($this->debit)(($this->valid)(), [($this->amount)('2')])->assertCreated()->json('data.id');

    ($this->cancelDebit)($id)->assertOk();
    ($this->cancelDebit)($id, 'Another reason')->assertOk()->assertJsonPath('data.cancel_reason', 'Entered by mistake');
    expect(DB::table('audit_logs')->where('subject_id', $id)->where('action', 'cancelled')->count())->toBe(1);
});

test('cancelling needs a reason', function (mixed $reason) {
    $id = ($this->debit)(($this->valid)(), [($this->amount)('2')])->assertCreated()->json('data.id');

    ($this->cancelDebit)($id, $reason)->assertUnprocessable()->assertOnlyJsonValidationErrors('reason');
})->with([null, '', str_repeat('a', 301)]);

test('refuses to cancel a debit note that credit notes already used, and changes nothing', function () {
    $invoice = ($this->valid)([[], ['product_id' => null]]);
    $debit = ($this->debit)($invoice, [($this->amount)('10')])->assertCreated()->json('data.id');
    $credit = ($this->credit)($invoice, [($this->amount)('50.01')], 'a')->assertCreated()->json('data.id');
    // A note for another line is not in the way.
    ($this->credit)($invoice, [($this->amount)('1', 2)], 'b')->assertCreated();
    $before = [($this->owed)($invoice), ($this->left)($invoice), DB::table('audit_logs')->count()];

    ($this->cancelDebit)($debit)->assertConflict()->assertExactJson([
        'message' => 'This debit note cannot be cancelled, because more was credited than the invoice would then allow. Cancel a credit note first (CN-000001), and then try again.',
        'reason' => 'already_credited',
    ]);
    expect([($this->owed)($invoice), ($this->left)($invoice), DB::table('audit_logs')->count()])->toBe($before);
    $this->getJson("{$this->base}/debit-notes/{$debit}")->assertJsonPath('data.status', 'rejected');

    ($this->cancelCredit)($credit)->assertOk();
    ($this->cancelDebit)($debit)->assertOk();
});

test('refuses to cancel a debit note that is part of the price of a credit note, although a refund would cover it', function () {
    // The figures of the review: RM 378.00, with 5 units of RM 10.00 on line 1 and RM 300.00 on line 2, both with 8% tax.
    $invoice = ($this->valid)([[], ['product_id' => null, 'quantity' => '2', 'unit_price' => '150']]);
    ($this->pay)($invoice, '378')->assertOk();
    expect(($this->owed)($invoice))->toBe(['paid', '0.00', '0.00']);
    $first = ($this->debit)($invoice, [($this->amount)('10')], 'first')->assertCreated()->json('data.id');
    expect(($this->owed)($invoice))->toBe(['partial', '10.80', '0.00']);
    // RM 12.00 for each unit instead of RM 10.00, so RM 4.32 of it comes from the first debit note.
    $credit = ($this->credit)($invoice, [($this->quantity)('2')])->assertCreated()->assertJsonPath('data.total_payable', '25.92')->json('data.id');
    expect(($this->owed)($invoice))->toBe(['refund_due', '0.00', '15.12']);
    $second = ($this->debit)($invoice, [($this->amount)('20', 2)], 'second')->assertCreated()->json('data.id');
    expect(($this->owed)($invoice))->toBe(['partial', '6.48', '0.00']);
    $audits = DB::table('audit_logs')->count();

    ($this->cancelDebit)($first)->assertConflict()->assertExactJson([
        'message' => 'This debit note cannot be cancelled, because its amount is part of the price in CN-000001. Cancel CN-000001 first, and then try again.',
        'reason' => 'already_credited',
    ]);
    expect(($this->owed)($invoice))->toBe(['partial', '6.48', '0.00'])->and(DB::table('audit_logs')->count())->toBe($audits);
    $this->getJson("{$this->base}/debit-notes/{$first}")->assertJsonPath('data.status', 'rejected');

    // The other one is for a line that no credit note is for.
    ($this->cancelDebit)($second)->assertOk();
    ($this->cancelCredit)($credit)->assertOk();
    ($this->cancelDebit)($first)->assertOk();
    expect(($this->owed)($invoice))->toBe(['paid', '0.00', '0.00']);
});

test('names every credit note whose price included the debit note, and no other', function () {
    $invoice = ($this->valid)([[], ['product_id' => null]]);
    ($this->credit)($invoice, [($this->quantity)('1')], 'before the debit note')->assertCreated()->assertJsonPath('data.number', 'CN-000001');
    $debit = ($this->debit)($invoice, [($this->amount)('10')])->assertCreated()->json('data.id');
    ($this->credit)($invoice, [($this->quantity)('1')], 'one')->assertCreated()->assertJsonPath('data.number', 'CN-000002');
    ($this->credit)($invoice, [($this->amount)('1')], 'an amount that the user chose')->assertCreated();
    ($this->credit)($invoice, [['line' => 2, 'quantity' => '1', 'goods_returned' => false]], 'another line')->assertCreated();
    ($this->credit)($invoice, [($this->quantity)('1')], 'two')->assertCreated()->assertJsonPath('data.number', 'CN-000005');
    $cancelled = ($this->credit)($invoice, [($this->quantity)('1')], 'cancelled')->assertCreated()->json('data.id');
    ($this->cancelCredit)($cancelled)->assertOk();

    ($this->cancelDebit)($debit)->assertConflict()->assertJsonPath('message', 'This debit note cannot be cancelled, because its amount is part of the price in '
        .'CN-000002 and CN-000005. Cancel CN-000002 and CN-000005 first, and then try again.');
});

test('a debit note can be cancelled when the units were credited before it', function () {
    $invoice = ($this->valid)();
    ($this->credit)($invoice, [($this->quantity)('2')])->assertCreated();
    $debit = ($this->debit)($invoice, [($this->amount)('10')])->assertCreated()->json('data.id');

    ($this->cancelDebit)($debit)->assertOk();
    expect(($this->owed)($invoice))->toBe(['unpaid', '32.40', '0.00']);
});

test('a debit note can be cancelled while the credit notes still fit the invoice', function () {
    $invoice = ($this->valid)();
    $debit = ($this->debit)($invoice, [($this->amount)('10')])->assertCreated()->json('data.id');
    ($this->credit)($invoice, [($this->amount)('50')])->assertCreated();

    ($this->cancelDebit)($debit)->assertOk();
    expect(($this->owed)($invoice))->toBe(['credited', '0.00', '0.00'])->and(($this->left)($invoice)[0]['taxable'])->toBe('0.00');
});

test('refuses to cancel when only the tax or the rounding would go below zero', function (string $price, array $credits, bool $fiveSen, string $percentage) {
    $rate = taxRateIn($this->company, ['name' => 'Rate', 'tax_type_code' => '02', 'percentage' => $percentage])->id;
    $invoice = ($this->valid)([['quantity' => '1', 'unit_price' => $price, 'product_id' => null, 'tax_rate_id' => $rate]], ['round_to_five_sen' => $fiveSen]);
    $debit = ($this->debit)($invoice, [($this->amount)('10')])->assertCreated()->json('data.id');
    foreach ($credits as $turn => $amount) {
        ($this->credit)($invoice, [($this->amount)($amount)], "credit-{$turn}")->assertCreated();
    }

    ($this->cancelDebit)($debit)->assertConflict()->assertJsonPath('reason', 'already_credited');
})->with([
    // Tax of 0.04 on the invoice, and six times 0.01 credited. The amount before tax and the total would still fit.
    'tax' => ['0.50', ['0.07', '0.07', '0.07', '0.07', '0.07', '0.07'], false, '8.00'],
    // RM 100.02 was rounded to RM 100.00.
    'rounding' => ['100.02', ['100.01'], true, '0.00'],
]);

test('names the credit note of another line when only the rounding is in the way', function () {
    $free = taxRateIn($this->company, ['name' => 'Rate', 'tax_type_code' => '02', 'percentage' => '0.00'])->id;
    $line = ['quantity' => '1', 'product_id' => null, 'tax_rate_id' => $free];
    // RM 100.02 was rounded to RM 100.00, and RM 100.01 of it is credited.
    $invoice = ($this->valid)([[...$line, 'unit_price' => '0.01'], [...$line, 'unit_price' => '100.01']], ['round_to_five_sen' => true]);
    $debit = ($this->debit)($invoice, [($this->amount)('10')])->assertCreated()->json('data.id');
    ($this->credit)($invoice, [($this->amount)('100.01', 2)])->assertCreated();

    expect(($this->cancelDebit)($debit)->assertConflict()->json('message'))->toContain('(CN-000001)');
});

test('both notes can be cancelled in any order once LHDN cancelled the invoice', function () {
    $invoice = ($this->valid)();
    $debit = ($this->debit)($invoice, [($this->amount)('10')])->assertCreated()->json('data.id');
    ($this->credit)($invoice, [($this->amount)('60')])->assertCreated();
    ($this->cancelOnLhdnWebsite)($invoice);

    ($this->cancelDebit)($debit)->assertOk()->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.invoice.status', 'cancelled');
});

/*
 * Cancelling the invoice
 */

test('T-20: an invoice with active notes cannot be cancelled, and names them', function (array $kinds, string $message) {
    $invoice = ($this->valid)();
    foreach ($kinds as $turn => $kind) {
        ($this->{$kind})($invoice, [($this->amount)('1')], "key-{$turn}")->assertCreated();
    }

    $this->postJson("{$this->base}/invoices/{$invoice->id}/cancel", ['reason' => 'Wrong buyer'])->assertConflict()->assertExactJson(['message' => $message]);
    Http::assertNothingSent();
})->with([
    'one' => [['debit'], 'This invoice has a debit note. Cancel DN-000001 first, and then cancel the invoice.'],
    'two' => [['debit', 'debit'], 'This invoice has debit notes. Cancel DN-000001 and DN-000002 first, and then cancel the invoice.'],
    'both kinds' => [['debit', 'credit'], 'This invoice has credit and debit notes. Cancel CN-000001 and DN-000001 first, and then cancel the invoice.'],
]);

test('an invoice can be cancelled again after its debit note', function () {
    $invoice = ($this->valid)();
    ($this->cancelDebit)(($this->debit)($invoice, [($this->amount)('1')])->assertCreated()->json('data.id'))->assertOk();
    Http::fake(['*/connect/token' => Http::response(['access_token' => 't', 'expires_in' => 3600]), '*/state' => Http::response(['uuid' => 'DOCUMENT1', 'status' => 'Cancelled'])]);

    $this->postJson("{$this->base}/invoices/{$invoice->id}/cancel", ['reason' => 'Wrong buyer'])->assertOk()->assertJsonPath('data.status', 'cancelled');
    expect(($this->stock)())->toBe('10.0000');
});

/*
 * Apart from the others
 */

test('a debit note is never treated as an invoice or a credit note', function () {
    $invoice = ($this->valid)();
    $id = ($this->debit)($invoice, [($this->amount)('1')])->assertCreated()->json('data.id');
    $credit = ($this->credit)($invoice, [($this->amount)('1')])->assertCreated()->json('data.id');
    $url = "{$this->base}/invoices/{$id}";
    $payment = ['amount' => '1', 'paid_on' => '2026-12-27', 'method' => '03', 'reference' => null];

    $this->getJson("{$this->base}/invoices")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $invoice->id);
    foreach (['', '/pdf', '/unprintable-text'] as $path) {
        $this->getJson("{$url}{$path}")->assertNotFound();
    }
    foreach (['duplicate', 'issue', 'send', 'check', 'cancel', 'payments', 'correction', 'credit-notes', 'debit-notes'] as $action) {
        $this->postJson("{$url}/{$action}", [...$payment, 'reason' => 'x', 'version' => 2], ['Idempotency-Key' => 'x'])->assertNotFound();
    }
    $this->getJson("{$this->base}/credit-notes/{$id}")->assertNotFound();
    ($this->cancelCredit)($id)->assertNotFound();
    foreach ([$invoice->id, $credit] as $other) {
        $this->getJson("{$this->base}/debit-notes/{$other}")->assertNotFound();
        ($this->cancelDebit)($other)->assertNotFound();
    }
    expect(array_column(($this->invoiceState)($invoice)['credit_notes'], 'number'))->toBe(['CN-000001'])
        ->and(array_column(($this->invoiceState)($invoice)['debit_notes'], 'number'))->toBe(['DN-000001']);
});

test('a debit note and its lines are never changed or deleted', function (Closure $change) {
    $id = ($this->debit)(($this->valid)(), [($this->amount)('1')])->assertCreated()->json('data.id');

    expect(fn () => currentCompany()->runFor($this->company, fn () => $change(DebitNote::query()->findOrFail($id))))->toThrow(LogicException::class);
})->with([
    'total' => [fn (DebitNote $note) => $note->forceFill(['total_payable' => '1'])->save()],
    'delete' => [fn (DebitNote $note) => $note->delete()],
    'line' => [fn (DebitNote $note) => $note->lines->first()->forceFill(['quantity' => '9'])->save()],
]);

test('T-25: another company cannot see, create or cancel a debit note', function () {
    $invoice = ($this->valid)();
    $id = ($this->debit)($invoice, [($this->amount)('1')])->assertCreated()->json('data.id');
    $other = Company::factory()->create(COMPANY_DETAILS);
    $this->user->companies()->attach($other, ['role' => CompanyRole::Owner]);
    $base = "/api/companies/{$other->id}";

    $this->getJson("{$base}/debit-notes/{$id}")->assertNotFound();
    $this->postJson("{$base}/debit-notes/{$id}/cancel", ['reason' => 'x'])->assertNotFound();
    $this->postJson("{$base}/invoices/{$invoice->id}/debit-notes", ['reason' => 'x', 'lines' => [($this->amount)('1')]], ['Idempotency-Key' => 'x'])->assertNotFound();
});

test('leaves out the ID of the buyer when it is a person', function () {
    $body = ($this->debit)(($this->valid)(), [($this->amount)('1')])->assertCreated()->getContent();

    expect($body)->not->toContain(CUSTOMER_DETAILS['id_value'])->not->toContain('id_type');
});
