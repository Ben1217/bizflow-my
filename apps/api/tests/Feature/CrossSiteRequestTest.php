<?php

use App\Auth\DevelopmentActor;
use App\Enums\CompanyRole;
use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

const APP_ORIGIN = 'http://localhost:8080';
const OTHER_ORIGIN = 'https://evil.example';

beforeEach(function () {
    config(['auth.guards.web.driver' => DevelopmentActor::DRIVER]);
    $this->company = Company::factory()->create(['name' => 'Original name']);
    User::factory()->create(['email' => DevelopmentActor::EMAIL])
        ->companies()->attach($this->company, ['role' => CompanyRole::Owner]);
    $this->url = "/api/companies/{$this->company->id}";
    // Every field, so that only the origin can stop the request.
    $this->profile = [
        ...array_fill_keys([
            'tin', 'registration_number', 'sst_number', 'msic_code', 'address_line_1', 'address_line_2',
            'address_line_3', 'postcode', 'city', 'state', 'country_code', 'phone', 'email',
        ], ''),
        'name' => 'Changed name',
        'registration_type' => 'BRN',
        'allow_negative_stock' => false,
    ];
});

dataset('cross-site headers', [
    'another site' => [['Sec-Fetch-Site' => 'cross-site', 'Origin' => OTHER_ORIGIN]],
    'another port on the same host' => [['Sec-Fetch-Site' => 'same-site', 'Origin' => 'http://localhost:3000']],
    'an older browser' => [['Origin' => OTHER_ORIGIN]],
    'a sandboxed page' => [['Origin' => 'null']],
]);

test('a cross-site JSON request cannot change data', function (array $headers) {
    $this->putJson($this->url, $this->profile, $headers)->assertForbidden();

    expect($this->company->fresh()?->name)->toBe('Original name');
})->with('cross-site headers');

test('a cross-site HTML form cannot change data by spoofing the method', function (array $headers) {
    $this->post($this->url, [...$this->profile, '_method' => 'PUT'], $headers)->assertForbidden();

    expect($this->company->fresh()?->name)->toBe('Original name');
})->with('cross-site headers');

test('the application itself can change data', function (array $headers) {
    config(['cors.allowed_origins' => [APP_ORIGIN]]);

    $this->putJson($this->url, $this->profile, $headers)->assertOk();

    expect($this->company->fresh()?->name)->toBe('Changed name');
})->with([
    'current browser' => [['Sec-Fetch-Site' => 'same-origin', 'Origin' => APP_ORIGIN]],
    'older browser' => [['Origin' => APP_ORIGIN]],
    'a client that is not a browser' => [[]],
]);

test('other origins are not allowed to read responses', function () {
    $origin = $this->getJson($this->url, ['Origin' => OTHER_ORIGIN])
        ->headers->get('Access-Control-Allow-Origin');

    expect($origin)->not->toBeIn(['*', OTHER_ORIGIN]);
});

test('only the application origin is allowed', function () {
    expect(config('cors.allowed_origins'))->toBe([config('app.url')]);
});
