<?php

use App\Auth\DevelopmentActor;
use App\Enums\CompanyRole;
use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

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

    $this->assertDatabaseHas('companies', ['id' => $this->company->id, ...profile()]);
});

test('optional fields can be cleared', function () {
    $this->company->update(profile());
    $empty = array_fill_keys(array_keys(profile()), '');

    $this->putJson($this->url, [...$empty, 'name' => 'Only a name', 'allow_negative_stock' => false])->assertOk();

    expect($this->company->fresh()?->only(array_keys(profile())))
        ->toBe([...array_fill_keys(array_keys(profile()), null), 'name' => 'Only a name', 'allow_negative_stock' => false]);
});

test('a new company does not allow negative stock', function () {
    $this->getJson($this->url)->assertOk()->assertJsonPath('data.allow_negative_stock', false);
});

test('rejects an invalid field and keeps the saved profile', function (string $field, mixed $value) {
    $this->company->update(profile());

    $this->putJson($this->url, profile([$field => $value]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);

    $this->assertDatabaseHas('companies', ['id' => $this->company->id, ...profile()]);
})->with([
    'missing name' => ['name', ''],
    'long name' => ['name', str_repeat('a', 301)],
    'long TIN' => ['tin', 'C12345678901234'],
    'TIN with symbols' => ['tin', 'C123-456'],
    'long registration number' => ['registration_number', str_repeat('1', 21)],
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
