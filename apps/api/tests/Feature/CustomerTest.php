<?php

use App\Auth\DevelopmentActor;
use App\Enums\CompanyRole;
use App\Models\Company;
use App\Models\Customer;
use App\Models\User;
use App\Tenancy\WrongCompanyException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

/**
 * @param  array<string, mixed>  $changes
 * @return array<string, mixed>
 */
function customer(array $changes = []): array
{
    return [
        'name' => 'Example Buyer Sdn. Bhd.',
        'tin' => 'C2584563200',
        'id_type' => 'BRN',
        'id_value' => '202001234567',
        'sst_number' => 'A01-2345-67891012',
        'phone' => '+60 3-1234 5678',
        'email' => 'buyer@example.test',
        'address_line_1' => '1 Example Street',
        'address_line_2' => null,
        'address_line_3' => null,
        'postcode' => '50000',
        'city' => 'Kuala Lumpur',
        'state' => 'Kuala Lumpur',
        'country_code' => 'MYS',
        'is_general_public' => false,
        ...$changes,
    ];
}

// What the app adds to a customer whose TIN was never checked.
const TIN_NOT_CHECKED = [
    'tin_status' => 'not_checked',
    'tin_checked_at' => null,
    'tin_advice' => null,
    'tin_check_obstacle' => 'Connect this company to MyInvois first.',
];

beforeEach(function () {
    config(['auth.guards.web.driver' => DevelopmentActor::DRIVER]);
    $this->company = Company::factory()->create();
    $this->otherCompany = Company::factory()->create();
    User::factory()->create(['email' => DevelopmentActor::EMAIL])
        ->companies()->attach($this->company, ['role' => CompanyRole::Owner]);
    $this->url = "/api/companies/{$this->company->id}/customers";
});

test('creates a customer in the current company with a TIN that is not checked', function () {
    $response = $this->postJson($this->url, customer())->assertCreated();

    $id = $response->json('data.id');
    $response->assertExactJson(['data' => ['id' => $id, ...TIN_NOT_CHECKED, ...customer()]]);
    $this->assertDatabaseHas('customers', [
        'id' => $id,
        'company_id' => $this->company->id,
        'tin_status' => 'not_checked',
        ...array_diff_key(customer(), ['id_value' => true]),
    ]);
});

test('shows, replaces and deletes a customer', function () {
    $id = customerIn($this->company)->id;
    $saved = ['data' => ['id' => $id, ...TIN_NOT_CHECKED,
        'tin_check_obstacle' => 'LHDN does not check the TIN of the general public.', ...customer(['is_general_public' => true])]];

    $this->putJson("{$this->url}/{$id}", customer(['is_general_public' => true]))->assertOk()->assertExactJson($saved);
    $this->getJson("{$this->url}/{$id}")->assertOk()->assertExactJson($saved);
    $this->deleteJson("{$this->url}/{$id}")->assertNoContent();

    $this->assertDatabaseMissing('customers', ['id' => $id]);
});

test('only the name and the general public flag are needed', function () {
    $empty = array_fill_keys(array_keys(customer()), '');

    $this->postJson($this->url, [...$empty, 'name' => 'Walk-in', 'is_general_public' => true])
        ->assertCreated()
        ->assertJsonPath('data.tin', null)
        ->assertJsonPath('data.id_value', null)
        ->assertJsonPath('data.is_general_public', true);
});

test('the ID value is stored encrypted', function () {
    $id = $this->postJson($this->url, customer())->json('data.id');

    $stored = DB::table('customers')->where('id', $id)->value('id_value');

    expect($stored)->not->toContain('202001234567')
        ->and(Crypt::decryptString($stored))->toBe('202001234567');
});

test('the longest ID fits its column once it is encrypted', function () {
    // Emoji need four bytes each, which is the most a character can take.
    $longest = str_repeat('😀', 20);

    $this->postJson($this->url, customer(['id_value' => $longest]))
        ->assertCreated()
        ->assertJsonPath('data.id_value', $longest);
});

test('rejects an invalid field and saves nothing', function (string $field, mixed $value) {
    $this->postJson($this->url, customer([$field => $value]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);

    $this->assertDatabaseEmpty('customers');
})->with([
    'missing name' => ['name', ''],
    'long name' => ['name', str_repeat('a', 301)],
    'long TIN' => ['tin', 'C12345678901234'],
    'TIN with symbols' => ['tin', 'C123-456'],
    'unknown ID type' => ['id_type', 'DRIVER'],
    'ID type as a list' => ['id_type', ['BRN']],
    'ID without a type' => ['id_type', ''],
    'type without an ID' => ['id_value', ''],
    'long ID' => ['id_value', str_repeat('1', 21)],
    'long SST number' => ['sst_number', str_repeat('1', 36)],
    'phone with letters' => ['phone', 'call me'],
    'long phone' => ['phone', str_repeat('1', 21)],
    'wrong email' => ['email', 'not-an-email'],
    'long address line' => ['address_line_1', str_repeat('a', 151)],
    'long postcode' => ['postcode', str_repeat('1', 51)],
    'long city' => ['city', str_repeat('a', 51)],
    'long state' => ['state', str_repeat('a', 51)],
    'country name instead of code' => ['country_code', 'Malaysia'],
    'missing general public flag' => ['is_general_public', null],
    'TIN status set by hand' => ['tin_status', 'valid'],
    'time of the TIN check set by hand' => ['tin_checked_at', '2026-12-27'],
    'company set by hand' => ['company_id', 'another-company'],
]);

test('the ID length depends on its type', function (string $type, int $longest) {
    $tooLong = customer(['id_type' => $type, 'id_value' => str_repeat('1', $longest + 1)]);

    $this->postJson($this->url, $tooLong)->assertUnprocessable()->assertJsonValidationErrors('id_value');
    $this->postJson($this->url, [...$tooLong, 'id_value' => str_repeat('1', $longest)])->assertCreated();
})->with([['BRN', 20], ['NRIC', 12], ['PASSPORT', 12], ['ARMY', 12]]);

test('lists customers by name in pages, without their ID values', function () {
    foreach (range(1, 21) as $number) {
        customerIn($this->company, ['name' => sprintf('Buyer %02d', $number), 'id_value' => 'SECRET']);
    }

    $this->getJson($this->url)
        ->assertOk()
        ->assertJsonCount(20, 'data')
        ->assertJsonPath('data.0.name', 'Buyer 01')
        ->assertJsonPath('meta.total', 21)
        ->assertJsonPath('meta.last_page', 2)
        ->assertJsonMissingPath('data.0.id_value')
        ->assertDontSee('SECRET');
    $this->getJson("{$this->url}?page=2")
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.name', 'Buyer 21');
});

test('finds customers by part of their name, TIN, phone or email', function (string $search, array $names) {
    customerIn($this->company, ['name' => 'Alpha 100%', 'tin' => 'C111', 'phone' => '0123', 'email' => 'a@one.test']);
    customerIn($this->company, ['name' => 'Beta_Shop', 'tin' => 'C222', 'phone' => '0456', 'email' => 'b@two.test']);
    customerIn($this->otherCompany, ['name' => 'Alpha Secret', 'tin' => 'C111', 'email' => 'a@one.test']);

    $found = $this->getJson("{$this->url}?".http_build_query(['search' => $search]))->assertOk()->json('data.*.name');

    expect($found)->toBe($names);
})->with([
    'name, any capitals' => ['aLpHa', ['Alpha 100%']],
    'TIN' => ['C22', ['Beta_Shop']],
    'phone' => ['456', ['Beta_Shop']],
    'email' => ['one.test', ['Alpha 100%']],
    'percent sign is not a wildcard' => ['%', ['Alpha 100%']],
    'underscore is not a wildcard' => ['_', ['Beta_Shop']],
    'backslash is not special' => ['\\', []],
    'nothing entered' => ['', ['Alpha 100%', 'Beta_Shop']],
    'customer of another company' => ['Secret', []],
]);

test('rejects a search that is not text', function () {
    $this->getJson("{$this->url}?search[]=a")->assertUnprocessable()->assertJsonValidationErrors('search');
});

test('T-24: a customer of another company looks like one that does not exist', function (string $method) {
    config(['app.debug' => false]);
    $foreign = customerIn($this->otherCompany, ['name' => 'Secret buyer']);
    $missingId = strtolower((string) Str::ulid());

    $forbidden = $this->json($method, "{$this->url}/{$foreign->id}", customer())->assertNotFound();
    $missing = $this->json($method, "{$this->url}/{$missingId}", customer())->assertNotFound();

    expect(str_replace($foreign->id, 'ID', (string) $forbidden->getContent()))
        ->toBe(str_replace($missingId, 'ID', (string) $missing->getContent()));
    $this->assertDatabaseHas('customers', ['id' => $foreign->id, 'name' => 'Secret buyer']);
})->with(['GET', 'PUT', 'DELETE']);

test('T-24: validation does not reveal that another company has the same customer', function () {
    customerIn($this->otherCompany, customer());

    $this->postJson($this->url, customer())->assertCreated();
});

test('T-25: a customer cannot be moved to another company', function () {
    $customer = customerIn($this->company);

    expect(fn () => currentCompany()->runFor(
        $this->company,
        fn () => $customer->company()->associate($this->otherCompany)->save(),
    ))->toThrow(WrongCompanyException::class)
        ->and(DB::table('customers')->value('company_id'))->toBe($this->company->id);
});

test('T-25: customer queries only reach the current company', function () {
    $own = customerIn($this->company);
    customerIn($this->otherCompany);

    expect(currentCompany()->runFor($this->company, fn () => Customer::pluck('id')->all()))->toBe([$own->id]);
});
