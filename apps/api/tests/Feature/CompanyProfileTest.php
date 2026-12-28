<?php

use App\Auth\DevelopmentActor;
use App\Enums\CompanyRole;
use App\Enums\IdType;
use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/**
 * @param  array<string, mixed>  $changes
 * @return array<string, mixed>
 */
function profile(array $changes = []): array
{
    return [
        'name' => 'Example Trading Sdn. Bhd.',
        'tin' => 'C1234567890',
        'registration_type' => 'BRN',
        'registration_number' => '202001012345',
        'sst_number' => 'W10-1808-32000001',
        'msic_code' => '46900',
        'address_line_1' => '1 Example Street',
        'address_line_2' => null,
        'address_line_3' => null,
        'postcode' => '50000',
        'city' => 'Kuala Lumpur',
        'state' => 'Kuala Lumpur',
        'country_code' => 'MYS',
        'phone' => '+60 3-1234 5678',
        'email' => 'accounts@example.test',
        'allow_negative_stock' => true,
        ...$changes,
    ];
}

beforeEach(function () {
    config(['auth.guards.web.driver' => DevelopmentActor::DRIVER]);
    $this->company = Company::factory()->create();
    User::factory()->create(['email' => DevelopmentActor::EMAIL])
        ->companies()->attach($this->company, ['role' => CompanyRole::Owner]);
    $this->url = "/api/companies/{$this->company->id}";
    // Straight from the table, where two of the fields are encrypted.
    $this->assertSaved = function (array $profile): void {
        $row = (array) DB::table('companies')->find($this->company->id);
        $saved = [...$row, 'tin' => Crypt::decryptString($row['tin']), 'registration_number' => Crypt::decryptString($row['registration_number'])];
        expect($saved)->toMatchArray([...$profile, 'allow_negative_stock' => (int) $profile['allow_negative_stock']]);
    };
});

test('the development actor can read the company profile', function () {
    $this->company->update(profile());

    $this->getJson($this->url)
        ->assertOk()
        ->assertExactJson(['data' => ['id' => $this->company->id, ...profile()]]);
});

test('the development actor can update every profile field', function () {
    $this->putJson($this->url, profile())
        ->assertOk()
        ->assertExactJson(['data' => ['id' => $this->company->id, ...profile()]]);

    ($this->assertSaved)(profile());
});

test('optional fields can be cleared', function () {
    $this->company->update(profile());
    $empty = array_fill_keys(array_keys(profile()), '');

    $this->putJson($this->url, [...$empty, 'name' => 'Only a name', 'registration_type' => 'BRN', 'allow_negative_stock' => false])->assertOk();

    expect($this->company->fresh()?->only(array_keys(profile())))
        ->toBe([...array_fill_keys(array_keys(profile()), null), 'name' => 'Only a name', 'registration_type' => IdType::BusinessRegistration, 'allow_negative_stock' => false]);
});

test('a new company does not allow negative stock', function () {
    $this->getJson($this->url)->assertOk()->assertJsonPath('data.allow_negative_stock', false);
});

test('a new company has a business registration number', function () {
    $this->getJson($this->url)->assertOk()->assertJsonPath('data.registration_type', 'BRN');
});

test('a person without a business registration can use another ID', function (string $type, string $id) {
    $this->putJson($this->url, profile(['registration_type' => $type, 'registration_number' => $id]))
        ->assertOk()
        ->assertJsonPath('data.registration_type', $type);

    $this->putJson($this->url, profile(['registration_type' => $type, 'registration_number' => "{$id}1234"]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('registration_number');
})->with([['NRIC', '900101015555'], ['PASSPORT', 'A12345678012'], ['ARMY', 'T12345678012']]);

test('a MyKad number can be typed as it is printed', function (string $typed) {
    $this->putJson($this->url, profile(['registration_type' => 'NRIC', 'registration_number' => $typed]))
        ->assertOk()
        ->assertJsonPath('data.registration_number', '900101015555');
})->with(['900101-01-5555', '900101 01 5555', '900101015555']);

test('a MyKad number needs 12 digits', function (string $typed) {
    $this->putJson($this->url, profile(['registration_type' => 'NRIC', 'registration_number' => $typed]))
        ->assertUnprocessable()
        ->assertJsonPath('errors.registration_number', ['A MyKad number has 12 digits.']);
})->with(['90010101555', '9001010155551', '90010101555A']);

test('other registration numbers keep their dashes', function () {
    $this->putJson($this->url, profile(['registration_number' => '1234567-A']))
        ->assertOk()
        ->assertJsonPath('data.registration_number', '1234567-A');
});

test('rejects an invalid field and keeps the saved profile', function (string $field, mixed $value) {
    $this->company->update(profile());

    $this->putJson($this->url, profile([$field => $value]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);

    ($this->assertSaved)(profile());
})->with([
    'missing name' => ['name', ''],
    'long name' => ['name', str_repeat('a', 301)],
    'long TIN' => ['tin', 'C12345678901234'],
    'TIN with symbols' => ['tin', 'C123-456'],
    'long registration number' => ['registration_number', str_repeat('1', 21)],
    'missing registration type' => ['registration_type', ''],
    'unknown registration type' => ['registration_type', 'DRIVER'],
    'registration type as a list' => ['registration_type', ['BRN']],
    'long SST number' => ['sst_number', str_repeat('1', 36)],
    'short MSIC code' => ['msic_code', '123'],
    'MSIC code with letters' => ['msic_code', 'ABCDE'],
    'long address line' => ['address_line_1', str_repeat('a', 151)],
    'long postcode' => ['postcode', str_repeat('1', 51)],
    'long city' => ['city', str_repeat('a', 51)],
    'long state' => ['state', str_repeat('a', 51)],
    'country name instead of code' => ['country_code', 'Malaysia'],
    'phone with letters' => ['phone', 'call me'],
    'long phone' => ['phone', str_repeat('1', 21)],
    'wrong email' => ['email', 'not-an-email'],
    'array instead of text' => ['city', ['Kuala Lumpur']],
    'missing stock setting' => ['allow_negative_stock', null],
    'stock setting in words' => ['allow_negative_stock', 'maybe'],
]);

test('rejects a request that leaves out a field', function () {
    $this->putJson($this->url, ['name' => 'Only a name'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['tin', 'email']);
});

test('rejects an unknown field', function () {
    $this->putJson($this->url, profile(['id' => 'another-id']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('id');
});
