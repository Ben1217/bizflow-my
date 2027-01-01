<?php

use App\Enums\CompanyRole;
use App\Models\Company;
use App\Models\CompanyMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Support\ScopedRecord;

uses(RefreshDatabase::class);

// Every other protected route must carry the company in its address.
const ROUTES_WITHOUT_COMPANY = [
    'GET api/health', 'GET api/auth/me', 'POST api/auth/login', 'POST api/auth/logout',
    'POST api/auth/forgot-password', 'POST api/auth/reset-password',
];

const COMPANY_PREFIX = 'api/companies/{company}';

function memberOf(Company $company): User
{
    $user = User::factory()->create();
    $user->companies()->attach($company, ['role' => CompanyRole::Owner]);

    return $user;
}

/**
 * An owner may do everything, so this member has a role that the app does not know.
 */
function memberWithoutPermissions(Company $company): User
{
    $user = memberOf($company);
    DB::table('company_members')->where('user_id', $user->id)->update(['role' => 'none']);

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

/**
 * @param  array<string, string>  $records
 */
function companyUrl(string $uri, string $companyId, array $records = []): string
{
    $url = str_replace('{company}', $companyId, $uri);
    foreach ($records as $name => $id) {
        $url = str_replace("{{$name}}", $id, $url);
    }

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

/**
 * A route with a record in its address needs a real one here, or it answers 404 before it checks permission.
 *
 * @return array<string, string>
 */
function routeRecords(Company $company): array
{
    $invoice = draftIn($company);
    $valid = validIn($company);

    return [
        'taxRate' => taxRateIn($company)->id,
        'customer' => customerIn($company)->id,
        'product' => productIn($company)->id,
        'invoice' => $invoice->id,
        'payment' => paymentOf($invoice)->id,
        'creditNote' => creditNoteOf($valid)->id,
        'debitNote' => debitNoteOf($valid)->id,
    ];
}

/**
 * Names the protected routes that do not answer 403 to a member without permissions, so they forgot to ask.
 *
 * @param  array<string, string>  $records
 * @return list<string>
 */
function routesWithoutPermissionCheck(Company $company, array $records): array
{
    return collect(apiRoutes())
        ->except(ROUTES_WITHOUT_COMPANY)
        ->reject(fn (array $route): bool => test()
            ->json($route['method'], companyUrl($route['uri'], $company->id, $records))
            ->status() === 403)
        ->keys()
        ->all();
}

test('every protected route checks permission', function () {
    $company = Company::factory()->create(COMPANY_DETAILS);
    $this->actingAs(memberWithoutPermissions($company));

    expect(routesWithoutPermissionCheck($company, routeRecords($company)))->toBe([]);
});

test('the permission check walk reaches routes with a record in the address', function () {
    $company = Company::factory()->create(COMPANY_DETAILS);
    $record = recordIn($company);
    $action = fn (Company $company, ScopedRecord $record): string => $record->id;
    Route::middleware(['api', 'auth', 'company'])->prefix(COMPANY_PREFIX)->group(function () use ($action): void {
        Route::get('/checked/{record}', $action)->middleware('can:view,record');
        Route::get('/unchecked/{record}', $action);
    });
    $this->actingAs(memberWithoutPermissions($company));

    expect(routesWithoutPermissionCheck($company, [...routeRecords($company), 'record' => $record->id]))
        ->toBe(['GET '.COMPANY_PREFIX.'/unchecked/{record}']);
});

test('T-24: a member cannot open a record of another company through their own company', function () {
    $company = Company::factory()->create();
    $foreignRecord = recordIn(Company::factory()->create());
    $ownRecord = recordIn($company);
    Route::middleware(['api', 'auth', 'company'])
        ->get(COMPANY_PREFIX.'/records/{record}', fn (Company $company, ScopedRecord $record): string => $record->id);
    $this->actingAs(memberOf($company));

    $this->getJson("/api/companies/{$company->id}/records/{$ownRecord->id}")->assertOk();
    $this->getJson("/api/companies/{$company->id}/records/{$foreignRecord->id}")->assertNotFound();
});
