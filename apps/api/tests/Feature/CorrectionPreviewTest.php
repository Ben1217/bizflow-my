<?php

use App\Actions\ChangeStock;
use App\Auth\DevelopmentActor;
use App\Enums\CompanyRole;
use App\Enums\StockReason;
use App\Models\Company;
use App\Models\MyInvoisConnection;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo('2026-12-27 02:00:00');
    Http::preventStrayRequests();
    config(['auth.guards.web.driver' => DevelopmentActor::DRIVER]);
    $this->company = Company::factory()->create(COMPANY_DETAILS);
    $user = User::factory()->create(['email' => DevelopmentActor::EMAIL]);
    $user->companies()->attach($this->company, ['role' => CompanyRole::Owner]);
    currentCompany()->runFor($this->company, fn () => MyInvoisConnection::factory()->create());
    Queue::fake();

    $this->product = productIn($this->company, ['sku' => 'CBL-001', 'track_stock' => true]);
    currentCompany()->runFor($this->company, fn () => app(ChangeStock::class)->handle($this->product, StockReason::OpeningBalance, '10', null, null));
    $this->rate = taxRateIn($this->company, ['name' => 'Service tax 8%', 'percentage' => '8.00']);
    $line = [
        'product_id' => $this->product->id, 'description' => 'Network cable', 'classification_code' => '022', 'unit_code' => 'MTR',
        'quantity' => '4', 'unit_price' => '10', 'discount' => '0', 'tax_rate_id' => $this->rate->id,
    ];
    $this->newLine = [...$line, 'product_id' => null, 'description' => 'Transport', 'quantity' => '1', 'saved_line' => null, 'keeps_saved_tax' => false];
    $this->invoice = invalidIn($this->company, ['lines' => [$line, [...$line, 'product_id' => null, 'description' => 'Installation', 'quantity' => '1', 'unit_price' => '50']]]);
    $this->url = "/api/companies/{$this->company->id}/invoices/{$this->invoice->id}/correction";
    $this->preview = fn (array $input): TestResponse => $this->postJson("{$this->url}/preview", $input);
    $this->rows = fn (): array => collect(Schema::getTableListing(schemaQualified: false))
        ->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->get()->all()])->all();
});

test('the preview saves nothing, and does not even try to', function (Closure $input, int $status) {
    Queue::fake();
    $before = ($this->rows)();
    $statements = [];
    DB::listen(function ($query) use (&$statements): void {
        $statements[] = strtolower(strtok($query->sql, ' '));
    });

    ($this->preview)($input->call($this))->assertStatus($status);

    // No insert, update, delete or savepoint, so nothing is written and rolled back either.
    expect(array_values(array_unique($statements)))->toBe(['select'])
        ->and(($this->rows)())->toEqual($before);
    Queue::assertNothingPushed();
})->with([
    'a correction that would work' => [fn () => [...correctionOf($this->invoice, ['notes' => 'Corrected', 'customer_details' => 'current']), 'lines' => [
        [...correctionOf($this->invoice)['lines'][0], 'quantity' => '2'], $this->newLine,
    ]], 200],
    'one with a shortage' => [fn () => correctionOf($this->invoice, firstLine: ['quantity' => '11']), 200],
    'one with details that are missing' => [fn () => correctionOf($this->invoice, ['customer_id' => null, 'lines' => []]), 200],
    'an old version' => [fn () => correctionOf($this->invoice, ['version' => 1]), 409],
    'an impossible amount' => [fn () => correctionOf($this->invoice, firstLine: ['discount' => '41']), 422],
]);

test('without changes, the preview says so', function () {
    ($this->preview)(correctionOf($this->invoice))->assertOk()->assertExactJson(['data' => [
        'total_excluding_tax' => '90.00', 'total_tax' => '7.20', 'total_including_tax' => '97.20', 'rounding' => '0.00', 'total_payable' => '97.20',
        'tax_subtotals' => [['tax_type_code' => '02', 'taxable' => '90.00', 'tax' => '7.20']],
        'changes' => [], 'lines' => [], 'is_reordered' => false, 'stock' => [], 'saved_taxes' => [],
        'newer_details' => ['customer' => [], 'company' => []], 'problems' => [], 'warnings' => [],
    ]]);
});

test('shows what changes before and after', function () {
    $input = correctionOf($this->invoice, ['notes' => 'Thank you', 'due_date' => '2027-01-31'], ['quantity' => '3']);
    $input['lines'] = [$input['lines'][0], $this->newLine];

    ($this->preview)($input)->assertOk()->assertJson(['data' => [
        'total_payable' => '43.20',
        'changes' => [
            ['field' => 'due_date', 'before' => null, 'after' => '2027-01-31'],
            ['field' => 'notes', 'before' => null, 'after' => 'Thank you'],
            ['field' => 'total_excluding_tax', 'before' => '90.00', 'after' => '40.00'],
            ['field' => 'total_tax', 'before' => '7.20', 'after' => '3.20'],
            ['field' => 'total_including_tax', 'before' => '97.20', 'after' => '43.20'],
            ['field' => 'total_payable', 'before' => '97.20', 'after' => '43.20'],
        ],
        'lines' => [
            ['type' => 'changed', 'line' => 1, 'saved_line' => 1, 'description' => 'Network cable', 'changes' => [
                ['field' => 'quantity', 'before' => '4.0000', 'after' => '3.0000'], ['field' => 'total', 'before' => '43.20', 'after' => '32.40'],
            ]],
            ['type' => 'added', 'line' => 2, 'saved_line' => null, 'description' => 'Transport', 'changes' => []],
            ['type' => 'removed', 'line' => null, 'saved_line' => 2, 'description' => 'Installation', 'changes' => []],
        ],
        'stock' => [['product_id' => $this->product->id, 'sku' => 'CBL-001', 'change' => '1.0000']],
        'problems' => [],
    ]])->assertJsonCount(6, 'data.changes')->assertJsonCount(3, 'data.lines');
});

test('names a product by its code, and not by its ID', function () {
    $other = productIn($this->company, ['sku' => 'PPR-A4']);

    ($this->preview)(correctionOf($this->invoice, firstLine: ['product_id' => $other->id]))->assertOk()
        ->assertJsonPath('data.lines.0.changes', [['field' => 'product_sku', 'before' => 'CBL-001', 'after' => 'PPR-A4']]);
});

test('says when the lines change places', function () {
    $input = correctionOf($this->invoice);

    ($this->preview)([...$input, 'lines' => array_reverse($input['lines'])])->assertOk()->assertJsonPath('data.is_reordered', true)->assertJsonPath('data.lines', []);
});

test('the ID number of a person is never shown, only that it changes', function () {
    $this->company->update(['registration_type' => 'NRIC', 'registration_number' => '900101015555']);
    currentCompany()->runFor($this->company, fn () => $this->invoice->customer->update(['id_type' => 'NRIC', 'id_value' => '900101015555', 'tin' => 'IG1234567890']));

    $response = ($this->preview)(correctionOf($this->invoice, ['customer_details' => 'current', 'company_details' => 'current']))->assertOk();

    $changes = collect($response->json('data.changes'))->keyBy('field');
    expect($changes['company.registration_number'])->toBe(['field' => 'company.registration_number', 'is_hidden' => true])
        ->and($changes['customer.id_value'])->toBe(['field' => 'customer.id_value', 'is_hidden' => true])
        ->and($changes['customer.tin'])->toBe(['field' => 'customer.tin', 'before' => CUSTOMER_DETAILS['tin'], 'after' => 'IG1234567890'])
        ->and($response->content())->not->toContain('900101015555')
        // Also not the older number, which could be the one of a person too.
        ->not->toContain(COMPANY_DETAILS['registration_number'])->not->toContain(CUSTOMER_DETAILS['id_value']);
});

test('an invoice from before the type of registration number was saved can be corrected', function () {
    $snapshot = Arr::except($this->invoice->company_snapshot, 'registration_type');
    DB::table('sales_documents')->update(['company_snapshot' => encrypt(json_encode($snapshot), false)]);

    ($this->preview)(correctionOf($this->invoice))->assertOk()
        ->assertJsonPath('data.changes', [])->assertJsonPath('data.newer_details.company', [])->assertJsonPath('data.problems', []);
    $this->postJson($this->url, correctionOf($this->invoice), ['Idempotency-Key' => 'key-1'])->assertOk();
});

test('the registration number of a business is shown', function () {
    $this->company->update(['registration_number' => '201901999999']);

    ($this->preview)(correctionOf($this->invoice, ['company_details' => 'current']))->assertOk()
        ->assertJsonPath('data.changes', [['field' => 'company.registration_number', 'before' => COMPANY_DETAILS['registration_number'], 'after' => '201901999999']]);
});

test('names the details that are different now, without their values', function () {
    $this->company->update(['city' => 'Klang']);
    currentCompany()->runFor($this->company, fn () => $this->invoice->customer->update(['id_value' => '201901999999', 'phone' => '+60312345678']));

    $response = ($this->preview)(correctionOf($this->invoice))->assertOk()
        ->assertJsonPath('data.newer_details', ['customer' => ['id_value', 'phone'], 'company' => ['city']])->assertJsonPath('data.changes', []);

    expect($response->content())->not->toContain('201901999999');
});

test('says when a saved tax is not the rate of today', function (Closure $change, ?array $today) {
    $change->call($this);

    ($this->preview)(correctionOf($this->invoice, firstLine: ['quantity' => '4']))->assertOk()->assertJsonPath('data.total_tax', '7.20')
        ->assertJsonPath('data.saved_taxes.0', [
            'line' => 1, 'saved' => ['name' => 'Service tax 8%', 'tax_type_code' => '02', 'percentage' => '8.00', 'exemption_reason' => null], 'today' => $today,
        ])->assertJsonCount(2, 'data.saved_taxes');
})->with([
    'changed' => [fn () => DB::table('tax_rates')->where('id', $this->rate->id)->update(['name' => 'Service tax 10%', 'percentage' => '10.00']),
        ['name' => 'Service tax 10%', 'tax_type_code' => '02', 'percentage' => '10.00', 'exemption_reason' => null]],
    'deleted' => [function () {
        DB::statement('SET FOREIGN_KEY_CHECKS = 0');
        DB::table('tax_rates')->where('id', $this->rate->id)->delete();
        DB::statement('SET FOREIGN_KEY_CHECKS = 1');
    }, null],
]);

test('the problems in the preview are the ones that stop the correction', function (Closure $input) {
    $input = $input->call($this);

    $problems = ($this->preview)($input)->assertOk()->json('data.problems');

    expect($problems)->not->toBe([])
        ->and($this->postJson($this->url, $input, ['Idempotency-Key' => 'key-1'])->assertUnprocessable()->json('errors'))->toBe($problems);
})->with([
    'a shortage' => [fn () => correctionOf($this->invoice, firstLine: ['quantity' => '10.5'])],
    'missing details' => [fn () => correctionOf($this->invoice, ['customer_id' => null, 'due_date' => '2026-12-01'], ['description' => null])],
    'less than was paid' => [function () {
        paymentOf($this->invoice, ['amount' => '97.20']);

        return correctionOf($this->invoice, firstLine: ['quantity' => '1']);
    }],
]);

test('text that the PDF cannot print is only a warning', function () {
    ($this->preview)(correctionOf($this->invoice, ['notes' => "Thanks \u{1F600}"]))->assertOk()
        ->assertJsonPath('data.warnings.0.field', 'notes')->assertJsonPath('data.problems', []);
});
