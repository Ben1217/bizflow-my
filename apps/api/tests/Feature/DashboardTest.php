<?php

use App\Actions\CreateCreditNote;
use App\Actions\CreateDebitNote;
use App\Auth\DevelopmentActor;
use App\Enums\CompanyRole;
use App\Jobs\SubmitInvoice;
use App\Models\Company;
use App\Models\Note;
use App\Models\SalesDocument;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoInvoiceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

// Noon on 10 February in Malaysia
const TODAY = '2027-02-10 04:00:00';

beforeEach(function () {
    $this->travelTo(TODAY);
    config(['auth.guards.web.driver' => DevelopmentActor::DRIVER]);
    $this->company = Company::factory()->create(COMPANY_DETAILS);
    User::factory()->create(['email' => DevelopmentActor::EMAIL])
        ->companies()->attach($this->company, ['role' => CompanyRole::Owner]);
    $this->dashboard = fn (): array => $this->getJson("/api/companies/{$this->company->id}/dashboard")->assertOk()->json('data');
});

/**
 * Sets a status as LHDN's answer or a cancellation would.
 */
function withStatus(SalesDocument $invoice, string $status): SalesDocument
{
    $cancelled = $status === 'cancelled' ? ['cancel_reason' => 'Wrong buyer', 'cancelled_at' => now()] : [];
    DB::table('sales_documents')->where('id', $invoice->id)->update(['status' => $status, ...$cancelled]);

    return $invoice;
}

/**
 * Issued on 1 January, because no invoice can be issued after its due date.
 */
function dueOn(Company $company, string $dueDate, string $price = '100'): SalesDocument
{
    test()->travelTo('2027-01-01 04:00:00');
    $invoice = issuedIn($company, $price, ['due_date' => $dueDate]);
    test()->travelTo(TODAY);

    return $invoice;
}

/**
 * @param  class-string<CreateCreditNote|CreateDebitNote>  $action
 */
function noteFor(SalesDocument $invoice, string $action, string $amount): Note
{
    return currentCompany()->runFor(Company::query()->findOrFail($invoice->company_id), fn (): SalesDocument => whileConnected(
        fn (): Note => app($action)->handle($invoice->fresh(), 'Price', [['line' => 1, 'amount' => $amount]], (string) Str::uuid(), User::factory()->create()),
    ));
}

/**
 * @param  array<string, mixed>  $dashboard
 * @return array<string, array{string, string}>
 */
function monthsOf(array $dashboard): array
{
    return collect($dashboard['months'])->mapWithKeys(fn (array $month): array => [$month['month'] => [$month['sales'], $month['received']]])->all();
}

test('an empty company has six months of nothing', function () {
    $dashboard = ($this->dashboard)();

    expect($dashboard['owed'])->toBe(['amount' => '0.00', 'invoices' => 0])
        ->and($dashboard['overdue'])->toBe(['amount' => '0.00', 'invoices' => 0])
        ->and($dashboard['needs_you'])->toBe(['needs_attention' => 0, 'rejected' => 0, 'invalid' => 0, 'draft' => 0])
        ->and($dashboard['refused_notes'])->toBe(['total' => 0, 'latest' => []])
        ->and($dashboard['latest_invoices'])->toBe([])
        ->and(monthsOf($dashboard))->toBe(array_fill_keys(
            ['2026-09', '2026-10', '2026-11', '2026-12', '2027-01', '2027-02'], ['0.00', '0.00'],
        ));
});

test('adds up what is owed after payments and notes, and leaves out voided payments', function () {
    $partial = issuedIn($this->company, '100.10');
    paymentOf($partial, ['amount' => '40.05', 'paid_on' => '2027-02-10']);
    paymentOf($partial, ['amount' => '50.00', 'paid_on' => '2027-02-10', 'voided_at' => now(), 'voided_by' => User::factory()->create()->id]);
    $noted = validIn($this->company);
    noteFor($noted, CreateDebitNote::class, '20.00');
    noteFor($noted, CreateCreditNote::class, '5.50');
    paymentOf(issuedIn($this->company, '30'), ['amount' => '30.00', 'paid_on' => '2027-02-10']);

    $dashboard = ($this->dashboard)();

    // 100.10 - 40.05 = 60.05, and 100 + 20 - 5.50 = 114.50. Nothing is left of the third.
    expect($dashboard['owed'])->toBe(['amount' => '174.55', 'invoices' => 2])
        // Sales are 100.10 + 100 + 20 - 5.50 + 30
        ->and(monthsOf($dashboard)['2027-02'])->toBe(['244.60', '70.05']);
});

test('a refund that is due does not lower what other customers owe', function () {
    $refund = validIn($this->company);
    paymentOf($refund, ['amount' => '100.00', 'paid_on' => '2027-02-10']);
    noteFor($refund, CreateCreditNote::class, '25.00');
    issuedIn($this->company, '60');

    expect(($this->dashboard)()['owed'])->toBe(['amount' => '60.00', 'invoices' => 1]);
});

test('is overdue only after the due date in Malaysia', function () {
    dueOn($this->company, '2027-02-09', '10');
    dueOn($this->company, '2027-02-10', '20');
    issuedIn($this->company, '40');
    paymentOf(dueOn($this->company, '2027-01-01', '80'), ['amount' => '80.00']);

    expect(($this->dashboard)()['overdue'])->toBe(['amount' => '10.00', 'invoices' => 1]);

    // Still 10 February in UTC, but already the 11th in Malaysia.
    $this->travelTo('2027-02-10 16:00:00');
    expect(($this->dashboard)()['overdue'])->toBe(['amount' => '30.00', 'invoices' => 2]);
});

test('counts an issued invoice unless it is cancelled, rejected or invalid', function (string $status, bool $counts) {
    withStatus(dueOn($this->company, '2027-01-01'), $status);

    $dashboard = ($this->dashboard)();

    expect($dashboard['owed']['invoices'])->toBe($counts ? 1 : 0)
        ->and($dashboard['overdue']['invoices'])->toBe($counts ? 1 : 0)
        ->and(monthsOf($dashboard)['2027-01'][0])->toBe($counts ? '100.00' : '0.00');
})->with([
    ['queued', true], ['needs_reconciliation', true], ['submitted', true], ['valid', true],
    ['cancelled', false], ['rejected', false], ['invalid', false],
]);

test('a draft is never a sale', function () {
    draftIn($this->company, ['total_excluding_tax' => '100', 'total_payable' => '100', 'due_date' => '2027-01-01']);

    $dashboard = ($this->dashboard)();

    expect($dashboard['owed']['invoices'])->toBe(0)
        ->and(monthsOf($dashboard)['2027-02'][0])->toBe('0.00');
});

test('a note counts as sales only while LHDN did not refuse it and its invoice counts', function () {
    $invoice = validIn($this->company);
    $note = noteFor($invoice, CreateCreditNote::class, '30.00');
    expect(monthsOf(($this->dashboard)())['2027-02'][0])->toBe('70.00');

    withStatus($note, 'rejected');
    expect(monthsOf(($this->dashboard)())['2027-02'][0])->toBe('100.00');

    withStatus($note, 'valid');
    withStatus($invoice, 'cancelled');
    expect(monthsOf(($this->dashboard)())['2027-02'][0])->toBe('0.00');
});

test('sales are before tax, and what is owed is with tax', function () {
    $rate = taxRateIn($this->company, ['name' => 'Service tax', 'tax_type_code' => '02', 'percentage' => '8.00']);
    issuedIn($this->company, changes: ['lines' => [[
        'product_id' => null, 'description' => 'Consulting', 'classification_code' => '022', 'unit_code' => 'HUR',
        'quantity' => '1', 'unit_price' => '100', 'discount' => '0', 'tax_rate_id' => $rate->id,
    ]]]);

    $dashboard = ($this->dashboard)();

    expect(monthsOf($dashboard)['2027-02'][0])->toBe('100.00')
        ->and($dashboard['owed']['amount'])->toBe('108.00');
});

test('puts each amount in its month in Malaysia, and a note in its own month', function () {
    // The last minute of August, and the first of September, which the six months start with.
    $this->travelTo('2026-08-31 15:59:00');
    issuedIn($this->company, '1000');
    $this->travelTo('2026-08-31 16:00:00');
    issuedIn($this->company, '10');
    $this->travelTo('2027-01-31 15:59:00');
    $january = validIn($this->company);
    $this->travelTo('2027-01-31 16:00:00');
    issuedIn($this->company, '7');
    noteFor($january, CreateCreditNote::class, '50.00');
    foreach (['2026-08-31' => '1.00', '2026-09-01' => '2.00', '2027-01-31' => '3.00', '2027-02-01' => '4.00'] as $date => $amount) {
        paymentOf($january, ['amount' => $amount, 'paid_on' => $date]);
    }

    expect(monthsOf(($this->dashboard)()))->toBe([
        '2026-09' => ['10.00', '2.00'], '2026-10' => ['0.00', '0.00'], '2026-11' => ['0.00', '0.00'],
        // More was credited than sold in February: 7 - 50
        '2026-12' => ['0.00', '0.00'], '2027-01' => ['100.00', '3.00'], '2027-02' => ['-43.00', '4.00'],
    ]);
});

test('names six different months on the last day of a long month', function () {
    $this->travelTo('2027-08-31 04:00:00');

    expect(array_keys(monthsOf(($this->dashboard)())))->toBe(['2027-03', '2027-04', '2027-05', '2027-06', '2027-07', '2027-08']);
});

test('counts what needs the user as the invoice list does', function () {
    draftIn($this->company);
    draftIn($this->company);
    withStatus(issuedIn($this->company), 'rejected');
    invalidIn($this->company);
    withStatus(issuedIn($this->company), 'needs_reconciliation');
    issuedIn($this->company);

    $counts = ($this->dashboard)()['needs_you'];

    expect($counts)->toBe(['needs_attention' => 1, 'rejected' => 1, 'invalid' => 1, 'draft' => 2]);
    foreach ($counts as $status => $count) {
        $this->getJson("/api/companies/{$this->company->id}/invoices?status={$status}")->assertJsonPath('meta.total', $count);
    }
});

test('names the notes that LHDN refused, until they or their invoice are cancelled', function () {
    $invoice = validIn($this->company);
    $credit = withStatus(noteFor($invoice, CreateCreditNote::class, '5.00'), 'rejected');
    $debit = withStatus(noteFor($invoice, CreateDebitNote::class, '5.00'), 'invalid');
    withStatus(noteFor($invoice, CreateDebitNote::class, '5.00'), 'valid');
    withStatus(issuedIn($this->company), 'rejected');

    expect(($this->dashboard)()['refused_notes'])->toBe(['total' => 2, 'latest' => [
        ['id' => $debit->id, 'type' => 'debit_note', 'number' => $debit->number, 'status' => 'invalid'],
        ['id' => $credit->id, 'type' => 'credit_note', 'number' => $credit->number, 'status' => 'rejected'],
    ]]);

    withStatus($debit, 'cancelled');
    expect(array_column(($this->dashboard)()['refused_notes']['latest'], 'id'))->toBe([$credit->id]);

    withStatus($invoice, 'cancelled');
    expect(($this->dashboard)()['refused_notes'])->toBe(['total' => 0, 'latest' => []]);
});

test('shows at most ten refused notes, but counts them all', function () {
    $invoice = validIn($this->company);
    foreach (range(1, 11) as $ignored) {
        withStatus(noteFor($invoice, CreateDebitNote::class, '1.00'), 'rejected');
    }

    $notes = ($this->dashboard)()['refused_notes'];

    expect($notes['total'])->toBe(11)->and($notes['latest'])->toHaveCount(10);
});

test('shows the latest five invoices, with the newest first and no notes', function () {
    $ids = collect(range(1, 6))->map(fn (): string => draftIn($this->company)->id);
    $newest = validIn($this->company);
    creditNoteOf($newest);

    $latest = ($this->dashboard)()['latest_invoices'];

    expect(array_column($latest, 'id'))->toBe([$newest->id, ...$ids->reverse()->take(4)->values()])
        ->and($latest[0]['number'])->toBe($newest->number)
        ->and($latest[0]['payment_status'])->toBe('unpaid');
});

test('T-24: nothing of another company is shown or counted', function () {
    $empty = ($this->dashboard)();
    $other = Company::factory()->create(COMPANY_DETAILS);
    draftIn($other);
    withStatus(issuedIn($other), 'rejected');
    dueOn($other, '2027-01-01');
    $invoice = validIn($other);
    withStatus(creditNoteOf($invoice), 'rejected');
    paymentOf($invoice, ['amount' => '5.00', 'paid_on' => '2027-02-10']);

    expect(($this->dashboard)())->toBe($empty);
});

test('T-35: the sample invoices give the amounts that were worked out by hand', function () {
    Queue::fake([SubmitInvoice::class]);
    $this->seed(DatabaseSeeder::class);
    $this->seed(DemoInvoiceSeeder::class);
    $this->company = Company::query()->where('name', DemoInvoiceSeeder::COMPANY_NAME)->sole();

    $dashboard = ($this->dashboard)();

    // Before tax: 6,500.00 + 1,500.00 + 980.00 + 4,920.00. With 8% tax: 7,020.00, 1,620.00, 1,058.40 and 5,313.60.
    expect(monthsOf($dashboard)['2027-02'])->toBe(['13900.00', '1678.40'])
        // 7,020.00 + (1,620.00 - 620.00) + 0.00 + 5,313.60
        ->and($dashboard['owed'])->toBe(['amount' => '13333.60', 'invoices' => 3])
        ->and($dashboard['needs_you']['draft'])->toBe(2);
});
