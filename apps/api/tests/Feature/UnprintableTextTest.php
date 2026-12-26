<?php

use App\Auth\DevelopmentActor;
use App\Enums\CompanyRole;
use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['auth.guards.web.driver' => DevelopmentActor::DRIVER]);
    $this->company = Company::factory()->create(COMPANY_DETAILS);
    $this->otherCompany = Company::factory()->create();
    $user = User::factory()->create(['email' => DevelopmentActor::EMAIL]);
    $user->companies()->attach($this->company, ['role' => CompanyRole::Owner]);
    $this->customer = customerIn($this->company, CUSTOMER_DETAILS);
    $this->url = "/api/companies/{$this->company->id}/invoices";

    $this->line = fn (array $changes = []): array => [
        'product_id' => null, 'description' => 'Cable', 'classification_code' => '022', 'unit_code' => 'MTR',
        'quantity' => '1', 'unit_price' => '10', 'discount' => '0', 'tax_rate_id' => null, ...$changes,
    ];
    $this->draft = fn (array $changes = []): string => $this->postJson($this->url, [
        'customer_id' => $this->customer->id, 'due_date' => null, 'payment_terms' => null, 'notes' => null,
        'round_to_five_sen' => false, 'lines' => [($this->line)()], ...$changes,
    ])->assertCreated()->json('data.id');
    $this->check = fn (string $id): TestResponse => $this->getJson("{$this->url}/{$id}/unprintable-text");
});

test('finds nothing when the PDF can print everything', function (?string $text) {
    ($this->check)(($this->draft)(['notes' => $text]))->assertOk()->assertExactJson(['data' => []]);
})->with([
    'Malay and English' => ['Terima kasih! Thank you – 50% "off" @ RM10'],
    'Chinese' => ['陈记贸易有限公司 發貨單'],
    'Vietnamese' => ['Nguyễn'],
    'several lines' => ["One\r\nTwo\tThree"],
    'nothing' => [null],
]);

test('finds text that the PDF would leave out or print wrongly', function (string $text, string $found) {
    ($this->check)(($this->draft)(['notes' => $text]))->assertOk()
        ->assertExactJson(['data' => [['field' => 'notes', 'message' => "Notes: “{$found}”"]]]);
})->with([
    'Tamil between English' => ['Thank you நன்றி again', 'நன்றி'],
    'emoji' => ['Thanks 😀', '😀'],
    'Korean' => ['감사합니다', '감사합니다'],
    // The font has these letters, but Dompdf neither joins them nor writes them from right to left.
    'Jawi' => ['Terima kasih تريما', 'تريما'],
    'Hebrew' => ['תודה', 'תודה'],
    'a long text, of which the start is enough' => [str_repeat('த', 100), str_repeat('த', 30).'…'],
]);

test('looks at everything that is printed, and says where it is', function () {
    $this->company->update(['name' => 'த Sdn. Bhd.', 'address_line_1' => '1 த']);
    currentCompany()->runFor($this->company, fn () => $this->customer->update(['name' => 'த', 'city' => 'த']));
    $rate = taxRateIn($this->company, [
        'name' => 'த rate', 'tax_type_code' => 'E', 'is_exempt' => true, 'percentage' => '0.00', 'exemption_reason' => 'த reason',
    ]);
    $id = ($this->draft)([
        'payment_terms' => 'த',
        'notes' => 'த',
        'lines' => [($this->line)(), ($this->line)(['description' => 'த', 'tax_rate_id' => $rate->id])],
    ]);

    expect(($this->check)($id)->assertOk()->json('data'))->toBe([
        ['field' => 'company.name', 'message' => 'Name of your company: “த”'],
        ['field' => 'company.address', 'message' => 'Address of your company: “த”'],
        ['field' => 'customer.name', 'message' => 'Name of the customer: “த”'],
        ['field' => 'customer.address', 'message' => 'Address of the customer: “த”'],
        ['field' => 'payment_terms', 'message' => 'Payment terms: “த”'],
        ['field' => 'notes', 'message' => 'Notes: “த”'],
        ['field' => 'lines.1.description', 'message' => 'Line 2, description: “த”'],
        ['field' => 'lines.1.tax_name', 'message' => 'Line 2, tax rate: “த”'],
        ['field' => 'lines.1.tax_exemption_reason', 'message' => 'Line 2, reason for the exemption: “த”'],
    ]);
});

test('works before a customer is chosen', function () {
    ($this->check)(($this->draft)(['customer_id' => null, 'lines' => []]))->assertOk()->assertExactJson(['data' => []]);
});

test('an issued invoice is too late to check', function () {
    ($this->check)(issuedIn($this->company)->id)->assertConflict();
});

test('T-24: a draft of another company cannot be checked', function () {
    ($this->check)(draftIn($this->otherCompany)->id)->assertNotFound();
});
