<?php

use App\Auth\DevelopmentActor;
use App\Models\Company;
use App\Models\CompanyMember;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\SecondCompanySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('seeds a second company with a different user, and the first user gets 404 for it', function () {
    $this->seed(DatabaseSeeder::class);
    $this->seed(SecondCompanySeeder::class);
    $this->seed(SecondCompanySeeder::class);
    config(['auth.guards.web.driver' => DevelopmentActor::DRIVER]);

    $firstUser = User::where('email', DevelopmentActor::EMAIL)->firstOrFail();
    $secondUser = User::where('email', SecondCompanySeeder::EMAIL)->firstOrFail();
    $firstCompany = $firstUser->companies()->sole();
    $secondCompany = $secondUser->companies()->sole();

    expect($secondCompany->id)->not->toBe($firstCompany->id)
        ->and([User::count(), Company::count(), CompanyMember::count()])->toBe([2, 2, 2]);
    $this->getJson("/api/companies/{$firstCompany->id}")->assertOk();
    $this->getJson("/api/companies/{$secondCompany->id}")->assertNotFound();
});
