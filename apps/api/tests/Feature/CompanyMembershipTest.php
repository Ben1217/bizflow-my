<?php

use App\Auth\DevelopmentActor;
use App\Enums\CompanyRole;
use App\Models\Company;
use App\Models\CompanyMember;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

test('users, companies and memberships have ULID keys', function () {
    $user = User::factory()->create();
    $company = Company::factory()->create();
    $user->companies()->attach($company, ['role' => CompanyRole::Owner]);

    $membership = CompanyMember::firstOrFail();

    expect(Str::isUlid($user->fresh()?->id))->toBeTrue()
        ->and(Str::isUlid($company->fresh()?->id))->toBeTrue()
        ->and(Str::isUlid($membership->id))->toBeTrue()
        ->and($membership->role)->toBe(CompanyRole::Owner);
});

test('a user can be a member of a company only once', function () {
    $user = User::factory()->create();
    $company = Company::factory()->create();
    $user->companies()->attach($company, ['role' => CompanyRole::Owner]);

    expect(fn () => $user->companies()->attach($company, ['role' => CompanyRole::Owner]))
        ->toThrow(UniqueConstraintViolationException::class);
});

test('a user or company with a membership cannot be deleted', function () {
    $user = User::factory()->create();
    $company = Company::factory()->create();
    $user->companies()->attach($company, ['role' => CompanyRole::Owner]);

    expect(fn () => $user->delete())->toThrow(QueryException::class)
        ->and(fn () => $company->delete())->toThrow(QueryException::class);
});

test('seeding twice keeps one user, one company and one Owner membership', function () {
    $this->seed(DatabaseSeeder::class);
    $this->seed(DatabaseSeeder::class);

    expect(User::count())->toBe(1)
        ->and(Company::count())->toBe(1)
        ->and(CompanyMember::count())->toBe(1)
        ->and(CompanyMember::firstOrFail()->role)->toBe(CompanyRole::Owner)
        ->and(User::firstOrFail()->email)->toBe(DevelopmentActor::EMAIL);
});
