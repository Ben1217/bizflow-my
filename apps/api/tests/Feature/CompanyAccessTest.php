<?php

use App\Enums\CompanyRole;
use App\Models\Company;
use App\Models\CompanyMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

// Every other protected route must carry the company in its address.
const ROUTES_WITHOUT_COMPANY = ['GET api/health', 'GET api/auth/me'];

const COMPANY_PREFIX = 'api/companies/{company}';

function memberOf(Company $company): User
{
    $user = User::factory()->create();
    $user->companies()->attach($company, ['role' => CompanyRole::Owner]);

    return $user;
}

/**
 * @return Collection<string, array{method: string, uri: string}>
 */
function companyRoutes(): Collection
{
    return collect(apiRoutes())
        ->filter(fn (array $route): bool => str_starts_with($route['uri'], COMPANY_PREFIX));
}

function companyUrl(string $uri, string $companyId): string
{
    $url = str_replace('{company}', $companyId, $uri);

    return '/'.preg_replace('/\{[^}]+\}/', strtolower((string) Str::ulid()), $url);
}

test('T-24: every company route has the company in its address', function () {
    $otherRoutes = collect(apiRoutes())->except(ROUTES_WITHOUT_COMPANY)->diffKeys(companyRoutes());

    expect($otherRoutes->keys()->all())->toBe([])
        ->and(companyRoutes())->not->toBeEmpty();
});

test('T-24: a member can open the company', function () {
    $company = Company::factory()->create();
    Gate::before(fn (User $user): bool => true);

    $this->actingAs(memberOf($company))
        ->getJson("/api/companies/{$company->id}")
        ->assertOk()
        ->assertJsonPath('data.id', $company->id);
});

test('T-24: a non-member gets the same 404 as for a company that does not exist', function () {
    $ownCompany = Company::factory()->create();
    $otherCompany = Company::factory()->create(['name' => 'Other Company']);
    memberOf($otherCompany);
    $missingId = strtolower((string) Str::ulid());
    // As in production, because a debug trace would differ between any two requests.
    config(['app.debug' => false]);
    // Permission is granted, so only the membership check can stop the request.
    Gate::before(fn (User $user): bool => true);
    $this->actingAs(memberOf($ownCompany));

    expect(companyRoutes())->not->toBeEmpty();
    companyRoutes()->each(function (array $route, string $name) use ($otherCompany, $missingId): void {
        $body = ['name' => 'Changed by an outsider'];
        $forbidden = $this->json($route['method'], companyUrl($route['uri'], $otherCompany->id), $body);
        $missing = $this->json($route['method'], companyUrl($route['uri'], $missingId), $body);

        expect($forbidden->status())->toBe(404, $name)
            ->and($missing->status())->toBe(404, $name)
            ->and($forbidden->json('message'))->toBe('Company not found.')
            ->and($forbidden->getContent())->toBe($missing->getContent());
    });

    expect($otherCompany->fresh()?->name)->toBe('Other Company')
        ->and(Company::count())->toBe(2)
        ->and(CompanyMember::count())->toBe(2);
});

test('T-24: the 404 comes before the permission check', function () {
    $otherCompany = Company::factory()->create();

    // Without any permission, a 403 here would tell an outsider that the company exists.
    $this->actingAs(User::factory()->create())
        ->getJson("/api/companies/{$otherCompany->id}")
        ->assertNotFound()
        ->assertJsonPath('message', 'Company not found.');
});

test('every protected route checks permission', function () {
    $company = Company::factory()->create();
    $this->actingAs(memberOf($company));

    // Nothing grants a permission here, so a route that does not answer 403 forgot to ask.
    $unchecked = collect(apiRoutes())
        ->except('GET api/health')
        ->reject(fn (array $route): bool => $this
            ->json($route['method'], companyUrl($route['uri'], $company->id))
            ->status() === 403);

    expect($unchecked->keys()->all())->toBe([]);
});
