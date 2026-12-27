<?php

use App\Auth\DevelopmentActor;
use App\Enums\CompanyRole;
use App\Enums\TaxType;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\SalesDocument;
use App\Models\SalesDocumentLine;
use App\Models\TaxRate;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

// The API refuses these amounts, or the tax rate they need cannot exist, so only the calculation itself is tested.
const CASES_THE_API_REFUSES = [
    'an exempt line has no tax even with a percentage',
    'a discount of 0.005 rounds up',
    'keeps every digit of very large amounts',
];

const AMOUNT_FIELDS = [
    'tax_subtotals', 'total_excluding_tax', 'total_tax', 'total_including_tax', 'rounding', 'total_payable',
];

/**
 * @param  array<string, mixed>  $changes
 * @return array<string, mixed>
 */
function invoice(array $changes = []): array
{
    return [
        'customer_id' => null,
        'due_date' => null,
        'payment_terms' => null,
        'notes' => null,
        'round_to_five_sen' => false,
        'lines' => [],
        ...$changes,
    ];
}

/**
 * @param  array<string, mixed>  $changes
 * @return array<string, mixed>
 */
function invoiceLine(array $changes = []): array
{
    return [
        'product_id' => null,
        'description' => 'Consulting',
        'classification_code' => '022',
        'unit_code' => 'HUR',
        'quantity' => '1',
        'unit_price' => '100',
        'discount' => '0',
        'tax_rate_id' => null,
        ...$changes,
    ];
}

/**
 * @param  array<string, mixed>  $line  a line of a shared money case
 */
function taxRateOfCase(Company $company, array $line): ?TaxRate
{
    $isExempt = $line['tax_type_code'] === TaxType::Exempt->value;

    return $line['tax_type_code'] === null ? null : taxRateIn($company, [
        'tax_type_code' => $line['tax_type_code'],
        'percentage' => $line['percentage'],
        'is_exempt' => $isExempt,
        'exemption_reason' => $isExempt ? 'Goods for export' : null,
    ]);
}

beforeEach(function () {
    config(['auth.guards.web.driver' => DevelopmentActor::DRIVER]);
    $this->company = Company::factory()->create();
    $this->otherCompany = Company::factory()->create();
    $this->user = User::factory()->create(['email' => DevelopmentActor::EMAIL]);
    $this->user->companies()->attach($this->company, ['role' => CompanyRole::Owner]);
    $this->url = "/api/companies/{$this->company->id}/invoices";
});

test('creates a draft with everything filled in', function () {
    $customer = customerIn($this->company);
    $product = productIn($this->company);
    $rate = taxRateIn($this->company, ['name' => 'Service tax 8%', 'percentage' => '8.00']);
    $header = [
        'customer_id' => $customer->id, 'due_date' => '2027-01-31', 'payment_terms' => '30 days',
        'notes' => 'Thank you', 'round_to_five_sen' => true,
    ];
    $line = invoiceLine(['product_id' => $product->id, 'quantity' => '3', 'unit_price' => '19.9', 'tax_rate_id' => $rate->id]);

    $response = $this->postJson($this->url, invoice([...$header, 'lines' => [$line]]))->assertCreated();

    $expected = ['data' => [
        'id' => $response->json('data.id'),
        'number' => null,
        'status' => 'draft',
        'version' => 1,
        'issue_date' => null,
        ...$header,
        'customer_name' => $customer->name,
        'customer_tin_warning' => null,
        'lines' => [[
            ...$line,
            'product_sku' => $product->sku,
            'quantity' => '3.0000', 'unit_price' => '19.9000', 'discount' => '0.00',
            'tax_name' => 'Service tax 8%', 'tax_type_code' => '02', 'tax_percentage' => '8.00',
            'tax_exemption_reason' => null,
            'gross' => '59.70', 'taxable' => '59.70', 'tax' => '4.78', 'total' => '64.48',
        ]],
        'tax_subtotals' => [['tax_type_code' => '02', 'taxable' => '59.70', 'tax' => '4.78']],
        'total_excluding_tax' => '59.70', 'total_tax' => '4.78', 'total_including_tax' => '64.48',
        'rounding' => '0.02', 'total_payable' => '64.50',
        'created_at' => $response->json('data.created_at'),
        'updated_at' => $response->json('data.updated_at'),
    ]];
    $response->assertExactJson($expected);
    $this->getJson("{$this->url}/{$response->json('data.id')}")->assertOk()->assertExactJson($expected);
    $this->assertDatabaseHas('sales_documents', [
        'id' => $response->json('data.id'), 'company_id' => $this->company->id, 'created_by' => $this->user->id,
    ]);
});

test('opening a draft takes as many queries for many lines as for one', function () {
    $line = fn (): array => invoiceLine(['product_id' => productIn($this->company)->id]);
    $queriesFor = function (int $lines) use ($line): int {
        $id = $this->postJson($this->url, invoice(['lines' => array_map($line, range(1, $lines))]))->json('data.id');
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson("{$this->url}/{$id}")->assertOk()->assertJsonCount($lines, 'data.lines');

        return count(DB::getQueryLog());
    };

    expect($queriesFor(5))->toBe($queriesFor(1));
});

test('an unfinished draft can be saved', function () {
    $line = invoiceLine(['description' => '', 'classification_code' => '', 'unit_code' => '', 'tax_rate_id' => '']);

    $this->postJson($this->url, invoice())->assertCreated()->assertJsonPath('data.total_payable', '0.00');
    $this->postJson($this->url, invoice(['lines' => [$line]]))
        ->assertCreated()
        ->assertJsonPath('data.lines.0.description', null)
        ->assertJsonPath('data.lines.0.tax_type_code', null)
        ->assertJsonPath('data.lines.0.total', '100.00')
        ->assertJsonPath('data.tax_subtotals', []);
});

test('saves and shows the amounts of the shared case', function (array $vector) {
    $lines = array_map(fn (array $line): array => invoiceLine([
        'quantity' => $line['quantity'],
        'unit_price' => $line['unit_price'],
        'discount' => $line['discount'],
        'tax_rate_id' => taxRateOfCase($this->company, $line)?->id,
    ]), $vector['lines']);

    $id = $this->postJson($this->url, invoice(['round_to_five_sen' => $vector['round_to_five_sen'], 'lines' => $lines]))
        ->assertCreated()
        ->json('data.id');

    $saved = $this->getJson("{$this->url}/{$id}")->assertOk()->json('data');
    $amountsOfLine = fn (array $line): array => array_intersect_key($line, ['gross' => 1, 'discount' => 1, 'taxable' => 1, 'tax' => 1, 'total' => 1]);
    expect(array_intersect_key($saved, array_flip(AMOUNT_FIELDS)))
        ->toEqual(array_diff_key($vector['expected'], ['lines' => 1]))
        ->and(array_map($amountsOfLine, $saved['lines']))->toEqual($vector['expected']['lines']);
})->with(fn (): array => array_diff_key(moneyVectors(), array_flip(CASES_THE_API_REFUSES)));

test('amounts sent by the browser are ignored', function () {
    $wrong = ['gross' => '1', 'taxable' => '1', 'tax' => '1', 'total' => '1'];
    $wrongTotals = array_fill_keys(AMOUNT_FIELDS, '0.01');

    $this->postJson($this->url, invoice([...$wrongTotals, 'lines' => [invoiceLine($wrong)]]))
        ->assertCreated()
        ->assertJsonPath('data.lines.0.total', '100.00')
        ->assertJsonPath('data.total_payable', '100.00');
});

test('replaces a draft and raises its version', function () {
    $lines = [invoiceLine(['description' => 'One']), invoiceLine(['description' => 'Two']), invoiceLine(['description' => 'Three'])];
    $id = $this->postJson($this->url, invoice(['notes' => 'Old', 'lines' => $lines]))->json('data.id');
    $descriptions = fn (): array => array_column($this->getJson("{$this->url}/{$id}")->json('data.lines'), 'description');

    $this->putJson("{$this->url}/{$id}", invoice(['version' => 1, 'lines' => [$lines[2], $lines[0]]]))
        ->assertOk()
        ->assertJsonPath('data.version', 2)
        ->assertJsonPath('data.notes', null)
        ->assertJsonPath('data.total_payable', '200.00');
    expect($descriptions())->toBe(['Three', 'One']);

    $this->putJson("{$this->url}/{$id}", invoice(['version' => 2, 'lines' => [...$lines, $lines[1]]]))
        ->assertOk()
        ->assertJsonPath('data.version', 3)
        ->assertJsonPath('data.total_payable', '400.00');
    expect($descriptions())->toBe(['One', 'Two', 'Three', 'Two']);
    $this->assertDatabaseCount('sales_document_lines', 4);
});

test('T-3: a save with an old version is refused and changes nothing', function () {
    $id = $this->postJson($this->url, invoice(['lines' => [invoiceLine()]]))->json('data.id');
    $this->putJson("{$this->url}/{$id}", invoice(['version' => 1, 'notes' => 'First tab', 'lines' => [invoiceLine()]]))->assertOk();
    $saved = $this->getJson("{$this->url}/{$id}")->json();

    $this->putJson("{$this->url}/{$id}", invoice(['version' => 1, 'notes' => 'Second tab']))
        ->assertConflict()
        ->assertExactJson([
            'message' => 'This invoice was changed somewhere else. Load the newer version to continue.',
            'reason' => 'stale_version',
        ]);
    $this->deleteJson("{$this->url}/{$id}?version=1")->assertConflict()->assertJsonPath('reason', 'stale_version');

    $this->getJson("{$this->url}/{$id}")->assertExactJson($saved);
});

test('an update and a delete need the version', function (mixed $version) {
    $id = draftIn($this->company)->id;

    $this->putJson("{$this->url}/{$id}", invoice(['version' => $version]))
        ->assertUnprocessable()->assertOnlyJsonValidationErrors('version');
    $this->deleteJson("{$this->url}/{$id}?".http_build_query(['version' => $version]))
        ->assertUnprocessable()->assertOnlyJsonValidationErrors('version');
})->with([null, 'abc', 0, 1.5]);

test('a new draft takes no version', function () {
    $this->postJson($this->url, invoice(['version' => 1]))
        ->assertUnprocessable()->assertOnlyJsonValidationErrors('version');
});

test('deletes a draft with its lines', function () {
    $id = $this->postJson($this->url, invoice(['lines' => [invoiceLine(), invoiceLine()]]))->json('data.id');

    $this->deleteJson("{$this->url}/{$id}?version=1")->assertNoContent();

    $this->assertDatabaseCount('sales_documents', 0);
    $this->assertDatabaseCount('sales_document_lines', 0);
});

test('a document that is no longer a draft cannot be changed or deleted', function () {
    $id = draftIn($this->company)->id;
    DB::table('sales_documents')->where('id', $id)->update(['status' => 'queued', 'number' => 'INV-000001']);
    $refusal = ['message' => 'This invoice is no longer a draft, so it cannot be changed or deleted.', 'reason' => 'not_draft'];

    $this->putJson("{$this->url}/{$id}", invoice(['version' => 1]))->assertConflict()->assertExactJson($refusal);
    $this->deleteJson("{$this->url}/{$id}?version=1")->assertConflict()->assertExactJson($refusal);

    $this->assertDatabaseHas('sales_documents', ['id' => $id, 'version' => 1]);
});

test('the tax rate is copied, and copied again on the next save', function () {
    $rate = taxRateIn($this->company, ['name' => 'Old name', 'percentage' => '6.00']);
    $lines = [invoiceLine(['tax_rate_id' => $rate->id])];
    $id = $this->postJson($this->url, invoice(['lines' => $lines]))->json('data.id');

    currentCompany()->runFor($this->company, fn () => $rate->update(['name' => 'New name', 'percentage' => '8.00']));

    $this->getJson("{$this->url}/{$id}")
        ->assertJsonPath('data.lines.0.tax_name', 'Old name')
        ->assertJsonPath('data.total_payable', '106.00');
    $this->putJson("{$this->url}/{$id}", invoice(['version' => 1, 'lines' => $lines]))
        ->assertJsonPath('data.lines.0.tax_name', 'New name')
        ->assertJsonPath('data.total_payable', '108.00');
});

test('the exemption reason is copied', function () {
    $rate = taxRateIn($this->company, [
        'tax_type_code' => 'E', 'percentage' => '0.00', 'is_exempt' => true, 'exemption_reason' => 'Goods for export',
    ]);

    $this->postJson($this->url, invoice(['lines' => [invoiceLine(['tax_rate_id' => $rate->id])]]))
        ->assertJsonPath('data.lines.0.tax_exemption_reason', 'Goods for export')
        ->assertJsonPath('data.tax_subtotals', [['tax_type_code' => 'E', 'taxable' => '100.00', 'tax' => '0.00']]);
});

test('records of another company are refused like records that do not exist', function () {
    $foreign = [
        'customer_id' => customerIn($this->otherCompany)->id,
        'product_id' => productIn($this->otherCompany)->id,
        'tax_rate_id' => taxRateIn($this->otherCompany)->id,
    ];
    $missing = array_fill_keys(array_keys($foreign), strtolower((string) Str::ulid()));
    $body = fn (array $ids): array => invoice([
        'customer_id' => $ids['customer_id'],
        'lines' => [invoiceLine(), invoiceLine(['product_id' => $ids['product_id'], 'tax_rate_id' => $ids['tax_rate_id']])],
    ]);

    $response = $this->postJson($this->url, $body($foreign))
        ->assertUnprocessable()
        ->assertOnlyJsonValidationErrors(['customer_id', 'lines.1.product_id', 'lines.1.tax_rate_id']);
    expect($this->postJson($this->url, $body($missing))->json('errors'))->toBe($response->json('errors'));

    $id = draftIn($this->company)->id;
    $this->putJson("{$this->url}/{$id}", ['version' => 1, ...$body($foreign)])->assertUnprocessable();
    $this->assertDatabaseCount('sales_document_lines', 0);
});

test('T-24: an invoice of another company cannot be opened, changed or deleted', function () {
    $foreign = "{$this->url}/".draftIn($this->otherCompany)->id;

    $this->getJson($foreign)->assertNotFound();
    $this->putJson($foreign, invoice(['version' => 1]))->assertNotFound();
    $this->deleteJson("{$foreign}?version=1")->assertNotFound();

    $this->assertDatabaseCount('sales_documents', 1);
});

test('the database refuses records of another company', function (Closure $columns) {
    $draft = draftIn($this->company);

    expect(fn () => $columns($draft->id, $this->otherCompany))->toThrow(QueryException::class, 'foreign key constraint fails');
})->with([
    'customer' => [fn (string $id, Company $other) => DB::table('sales_documents')->where('id', $id)
        ->update(['customer_id' => customerIn($other)->id])],
    'product' => [fn (string $id, Company $other) => insertLine($id, ['product_id' => productIn($other)->id])],
    'tax rate' => [fn (string $id, Company $other) => insertLine($id, [
        'tax_rate_id' => taxRateIn($other)->id, 'tax_type_code' => '02',
    ])],
    'document' => [fn (string $id, Company $other) => insertLine($id, ['company_id' => $other->id])],
]);

/**
 * Skips the application, so that only the database can refuse the row.
 *
 * @param  array<string, mixed>  $columns
 */
function insertLine(string $documentId, array $columns = []): void
{
    DB::table('sales_document_lines')->insert([
        'id' => strtolower((string) Str::ulid()),
        'company_id' => DB::table('sales_documents')->where('id', $documentId)->value('company_id'),
        'sales_document_id' => $documentId,
        'position' => 1,
        'quantity' => '1', 'unit_price' => '10', 'discount' => '0',
        'gross' => '10', 'taxable' => '10', 'tax' => '0', 'total' => '10',
        ...$columns,
    ]);
}

test('the database refuses impossible lines and documents', function (Closure $write) {
    $id = draftIn($this->company)->id;

    expect(fn () => $write($id))->toThrow(QueryException::class, 'Check constraint');
})->with([
    'quantity of zero' => [fn (string $id) => insertLine($id, ['quantity' => '0'])],
    'negative price' => [fn (string $id) => insertLine($id, ['unit_price' => '-1'])],
    'negative discount' => [fn (string $id) => insertLine($id, ['discount' => '-1'])],
    'discount above the line' => [fn (string $id) => insertLine($id, ['discount' => '10.01'])],
    'tax type without a rate' => [fn (string $id) => insertLine($id, ['tax_type_code' => '02'])],
    'draft with a number' => [fn (string $id) => DB::table('sales_documents')->update(['number' => 'INV-1'])],
    'issued without a number' => [fn (string $id) => DB::table('sales_documents')->update(['status' => 'queued'])],
]);

test('refuses invalid headers', function (array $changes, string $field) {
    $this->postJson($this->url, invoice($changes))->assertUnprocessable()->assertOnlyJsonValidationErrors($field);
})->with([
    'unknown field' => [['status' => 'queued'], 'status'],
    'date that does not exist' => [['due_date' => '2027-02-30'], 'due_date'],
    'date in another format' => [['due_date' => '31/01/2027'], 'due_date'],
    'long payment terms' => [['payment_terms' => str_repeat('a', 301)], 'payment_terms'],
    'long notes' => [['notes' => str_repeat('a', 2001)], 'notes'],
    'rounding choice missing' => [['round_to_five_sen' => null], 'round_to_five_sen'],
    'lines missing' => [['lines' => null], 'lines'],
    'lines as an object' => [['lines' => ['a' => invoiceLine()]], 'lines'],
    'customer as a number' => [['customer_id' => 1], 'customer_id'],
]);

test('refuses invalid lines', function (array $changes, string $field) {
    $this->postJson($this->url, invoice(['lines' => [invoiceLine(), invoiceLine($changes)]]))
        ->assertUnprocessable()
        ->assertOnlyJsonValidationErrors("lines.1.{$field}");
    $this->assertDatabaseCount('sales_documents', 0);
})->with([
    'unknown field' => [['tax_percentage' => '0'], 'tax_percentage'],
    'quantity of zero' => [['quantity' => '0'], 'quantity'],
    'negative quantity' => [['quantity' => '-1'], 'quantity'],
    'quantity with five decimals' => [['quantity' => '0.00001'], 'quantity'],
    'quantity as a number' => [['quantity' => 1.1], 'quantity'],
    'quantity in exponent form' => [['quantity' => '1e3'], 'quantity'],
    'quantity missing' => [['quantity' => null], 'quantity'],
    'negative price' => [['unit_price' => '-0.01'], 'unit_price'],
    'negative discount' => [['discount' => '-0.01'], 'discount'],
    'discount with three decimals' => [['discount' => '0.005'], 'discount'],
    'discount above the line' => [['discount' => '100.01'], 'discount'],
    'long description' => [['description' => str_repeat('a', 301)], 'description'],
    'unknown classification' => [['classification_code' => '046'], 'classification_code'],
    'invalid unit' => [['unit_code' => 'hour'], 'unit_code'],
    'unit LHDN does not have' => [['unit_code' => 'PCE'], 'unit_code'],
    'tax rate as a number' => [['tax_rate_id' => 1], 'tax_rate_id'],
    'line too large to store' => [['quantity' => '99999999999', 'unit_price' => '101'], 'quantity'],
]);

test('refuses values of the wrong shape', function () {
    $this->postJson($this->url, invoice(['lines' => ['text']]))->assertUnprocessable()->assertJsonValidationErrors('lines.0');
    $this->postJson($this->url, invoice(['customer_id' => ['x'], 'lines' => [invoiceLine(['tax_rate_id' => ['x']])]]))
        ->assertUnprocessable()->assertJsonValidationErrors(['customer_id', 'lines.0.tax_rate_id']);
});

test('refuses a total that is too large, although each line fits', function () {
    $line = invoiceLine(['quantity' => '60000000000', 'unit_price' => '100']);

    $this->postJson($this->url, invoice(['lines' => [$line]]))->assertCreated();
    $this->postJson($this->url, invoice(['lines' => [$line, $line]]))
        ->assertUnprocessable()->assertOnlyJsonValidationErrors('lines');
});

test('amounts may be written in unusual ways', function (string $quantity, string $price) {
    $this->postJson($this->url, invoice(['lines' => [invoiceLine(['quantity' => $quantity, 'unit_price' => $price])]]))
        ->assertCreated()->assertJsonPath('data.total_payable', '1.50');
})->with([['.5', '3'], ['3.', '.5'], ['+3', '0.5'], ['0003', '00.50']]);

test('takes at most 100 lines', function () {
    $this->postJson($this->url, invoice(['lines' => array_fill(0, 100, invoiceLine())]))
        ->assertCreated()->assertJsonPath('data.total_payable', '10000.00');
    $this->postJson($this->url, invoice(['lines' => array_fill(0, 101, invoiceLine())]))
        ->assertUnprocessable()->assertOnlyJsonValidationErrors('lines');
});

test('a failure halfway leaves the draft as it was', function () {
    $id = $this->postJson($this->url, invoice(['lines' => [invoiceLine(), invoiceLine()]]))->json('data.id');
    $saved = $this->getJson("{$this->url}/{$id}")->json();
    Exceptions::fake();
    SalesDocumentLine::updating(fn () => throw new RuntimeException('Forced failure'));

    $this->putJson("{$this->url}/{$id}", invoice(['version' => 1, 'lines' => [invoiceLine(['quantity' => '9'])]]))
        ->assertInternalServerError();

    Exceptions::assertReported(RuntimeException::class);
    $this->getJson("{$this->url}/{$id}")->assertExactJson($saved);
});

test('a copy has everything the user entered, no number, version 1 and the dates of today', function () {
    // Already the next day in Malaysia, while the server clock in UTC still says the 26th.
    $this->travelTo('2026-12-26 16:30:00');
    $product = productIn($this->company);
    $rate = taxRateIn($this->company, ['name' => 'Service tax 8%', 'percentage' => '8.00']);
    $body = invoice([
        'customer_id' => customerIn($this->company)->id, 'due_date' => '2025-01-31', 'payment_terms' => '30 days',
        'notes' => 'Thank you', 'round_to_five_sen' => true,
        'lines' => [
            invoiceLine(['product_id' => $product->id, 'quantity' => '3', 'unit_price' => '19.9', 'tax_rate_id' => $rate->id]),
            invoiceLine(['description' => 'Second', 'discount' => '5.50']),
        ],
    ]);
    $id = $this->postJson($this->url, $body)->json('data.id');
    $this->putJson("{$this->url}/{$id}", [...$body, 'version' => 1])->assertOk();
    $original = $this->getJson("{$this->url}/{$id}")->json('data');

    $copy = $this->postJson("{$this->url}/{$id}/duplicate")->assertCreated()->json('data');

    expect($copy)->toEqual([
        ...$original,
        'id' => $copy['id'], 'number' => null, 'version' => 1,
        'issue_date' => '2026-12-27', 'due_date' => '2026-12-27',
    ])->and($copy['id'])->not->toBe($id);
    $this->getJson("{$this->url}/{$copy['id']}")->assertExactJson(['data' => $copy]);
    $this->getJson("{$this->url}/{$id}")->assertExactJson(['data' => $original]);
    $this->assertDatabaseHas('sales_documents', ['id' => $copy['id'], 'created_by' => $this->user->id]);
});

test('a copy of an invoice without a due date has none either', function () {
    $id = $this->postJson($this->url, invoice())->json('data.id');

    $this->postJson("{$this->url}/{$id}/duplicate")->assertCreated()->assertJsonPath('data.due_date', null);
});

test('a copy of an issued invoice is a draft that can be edited', function () {
    $id = $this->postJson($this->url, invoice(['lines' => [invoiceLine()]]))->json('data.id');
    DB::table('sales_documents')->where('id', $id)->update(['status' => 'queued', 'number' => 'INV-000001']);

    $copy = $this->postJson("{$this->url}/{$id}/duplicate")
        ->assertCreated()
        ->assertJsonPath('data.status', 'draft')
        ->assertJsonPath('data.number', null)
        ->json('data.id');

    $this->putJson("{$this->url}/{$copy}", invoice(['version' => 1]))->assertOk();
    $this->assertDatabaseHas('sales_documents', ['id' => $id, 'status' => 'queued', 'number' => 'INV-000001']);
});

test('a copy uses the tax rate as it is now', function () {
    $rate = taxRateIn($this->company, ['percentage' => '6.00']);
    $id = $this->postJson($this->url, invoice(['lines' => [invoiceLine(['tax_rate_id' => $rate->id])]]))->json('data.id');
    currentCompany()->runFor($this->company, fn () => $rate->update(['percentage' => '8.00']));

    $this->postJson("{$this->url}/{$id}/duplicate")->assertJsonPath('data.total_payable', '108.00');
});

test('T-24: an invoice of another company cannot be copied', function () {
    $this->postJson("{$this->url}/".draftIn($this->otherCompany)->id.'/duplicate')->assertNotFound();

    $this->assertDatabaseCount('sales_documents', 1);
});

test('a customer, product or tax rate on a draft cannot be deleted', function () {
    $customer = customerIn($this->company);
    $product = productIn($this->company);
    $rate = taxRateIn($this->company);
    $line = invoiceLine(['product_id' => $product->id, 'tax_rate_id' => $rate->id]);
    $id = $this->postJson($this->url, invoice(['customer_id' => $customer->id, 'lines' => [$line]]))->json('data.id');
    $company = "/api/companies/{$this->company->id}";

    $this->deleteJson("{$company}/customers/{$customer->id}")->assertConflict()
        ->assertExactJson(['message' => 'Invoices still use this customer, so it cannot be deleted.']);
    $this->deleteJson("{$company}/products/{$product->id}")->assertConflict()
        ->assertExactJson(['message' => 'This product has stock history or is on an invoice, so it cannot be deleted.']);
    $this->deleteJson("{$company}/tax-rates/{$rate->id}")->assertConflict()
        ->assertExactJson(['message' => 'Products or invoices still use this tax rate, so it cannot be deleted.']);

    $this->deleteJson("{$this->url}/{$id}?version=1")->assertNoContent();
    $this->deleteJson("{$company}/customers/{$customer->id}")->assertNoContent();
});

test('two companies can use the same number, one company cannot', function () {
    $issue = fn (SalesDocument $document) => DB::table('sales_documents')->where('id', $document->id)
        ->update(['status' => 'queued', 'number' => 'INV-000001']);
    $issue(draftIn($this->company));
    $issue(draftIn($this->otherCompany));

    expect(fn () => $issue(draftIn($this->company)))->toThrow(QueryException::class, 'Duplicate entry');
});

test('audit log rows are never changed or deleted', function () {
    currentCompany()->set($this->company);
    $log = (new AuditLog)->forceFill([
        'user_id' => $this->user->id, 'action' => 'issued', 'subject_type' => 'invoice',
        'subject_id' => draftIn($this->company)->id, 'details' => ['number' => 'INV-000001'],
    ]);
    $log->save();

    expect(fn () => $log->forceFill(['action' => 'other'])->save())->toThrow(LogicException::class)
        ->and(fn () => $log->delete())->toThrow(LogicException::class);
    $this->assertDatabaseHas('audit_logs', ['id' => $log->id, 'action' => 'issued']);
});
