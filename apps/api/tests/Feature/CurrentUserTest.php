<?php

use App\Auth\DevelopmentActor;
use App\Models\Company;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function useDevDriver(): void
{
    config(['auth.guards.web.driver' => DevelopmentActor::DRIVER]);
}

test('the dev driver runs a request as the seeded Owner', function () {
    $this->seed(DatabaseSeeder::class);
    useDevDriver();

    $owner = User::where('email', DevelopmentActor::EMAIL)->firstOrFail();
    $company = $owner->companies()->firstOrFail();

    $this->getJson('/api/auth/me')
        ->assertOk()
        ->assertExactJson(['data' => [
            'user' => ['id' => $owner->id, 'name' => $owner->name, 'email' => $owner->email],
            'companies' => [['id' => $company->id, 'name' => $company->name]],
            'abilities' => ['*'],
        ]]);
});

test('lists only companies the user is a member of', function () {
    $this->seed(DatabaseSeeder::class);
    $otherCompany = Company::factory()->create();
    useDevDriver();

    $this->getJson('/api/auth/me')
        ->assertOk()
        ->assertJsonCount(1, 'data.companies')
        ->assertJsonMissing(['id' => $otherCompany->id]);
});

test('the dev driver rejects the request when the Owner is not seeded', function () {
    useDevDriver();

    $this->getJson('/api/auth/me')->assertUnauthorized();
});

test('the session driver ignores the seeded Owner', function () {
    $this->seed(DatabaseSeeder::class);

    $this->getJson('/api/auth/me')->assertUnauthorized();
});
