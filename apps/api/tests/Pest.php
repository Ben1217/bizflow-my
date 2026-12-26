<?php

use App\Enums\CompanyRole;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Product;
use App\Models\SalesDocument;
use App\Models\TaxRate;
use App\Models\User;
use App\Tenancy\BelongsToCompany;
use App\Tenancy\CurrentCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Routing\Route as RegisteredRoute;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\Finder\SplFileInfo;
use Tests\Support\ScopedRecord;
use Tests\TestCase;

pest()->extend(TestCase::class)->in('Feature');

const MONEY_VECTORS = __DIR__.'/../../../fixtures/money-vectors.json';

// Everything an invoice needs before it can be issued.
const COMPANY_DETAILS = [
    'name' => 'Syarikat Contoh Sdn. Bhd.',
    'tin' => 'C2584563222',
    'registration_number' => '202001234567',
    'sst_number' => null,
    'msic_code' => '46510',
    'address_line_1' => 'Lot 66',
    'address_line_2' => null,
    'address_line_3' => null,
    'postcode' => '50480',
    'city' => 'Kuala Lumpur',
    'state' => '14',
    'country_code' => 'MYS',
    'phone' => '+60312345678',
    'email' => null,
];

const CUSTOMER_DETAILS = [
    'name' => 'Kedai Maju',
    'tin' => 'C2584563200',
    'id_type' => 'BRN',
    'id_value' => '201901234567',
    'sst_number' => null,
    'phone' => '+60123456789',
    'email' => null,
    'address_line_1' => '12 Jalan Besar',
    'address_line_2' => null,
    'address_line_3' => null,
    'postcode' => null,
    'city' => 'Ipoh',
    'state' => '08',
    'country_code' => 'MYS',
    'is_general_public' => false,
];

/**
 * The frontend reads the same file, see apps/web/tests/invoice-amounts.test.ts.
 *
 * @return array<string, array{array<string, mixed>}>
 */
function moneyVectors(): array
{
    $vectors = json_decode((string) file_get_contents(MONEY_VECTORS), true, flags: JSON_THROW_ON_ERROR);

    return array_combine(array_column($vectors, 'name'), array_map(fn (array $vector): array => [$vector], $vectors));
}

/**
 * @return array<string, array{method: string, uri: string}>
 */
function apiRoutes(): array
{
    return collect(Route::getRoutes()->getRoutes())
        ->filter(fn (RegisteredRoute $route): bool => Str::startsWith($route->uri(), 'api/'))
        ->flatMap(fn (RegisteredRoute $route): array => collect($route->methods())
            ->reject(fn (string $method): bool => $method === 'HEAD')
            ->mapWithKeys(fn (string $method): array => [
                "{$method} {$route->uri()}" => ['method' => $method, 'uri' => $route->uri()],
            ])
            ->all())
        ->all();
}

function currentCompany(): CurrentCompany
{
    return app(CurrentCompany::class);
}

function recordIn(Company $company): ScopedRecord
{
    $user = User::factory()->create();
    $user->companies()->attach($company, ['role' => CompanyRole::Owner]);

    return ScopedRecord::withoutGlobalScopes()->where('user_id', $user->id)->firstOrFail();
}

/**
 * @param  array<string, mixed>  $attributes
 */
function taxRateIn(Company $company, array $attributes = []): TaxRate
{
    return currentCompany()->runFor($company, fn (): TaxRate => TaxRate::factory()->create($attributes));
}

/**
 * @param  array<string, mixed>  $attributes
 */
function customerIn(Company $company, array $attributes = []): Customer
{
    return currentCompany()->runFor($company, fn (): Customer => Customer::factory()->create($attributes));
}

/**
 * @param  array<string, mixed>  $attributes
 */
function productIn(Company $company, array $attributes = []): Product
{
    return currentCompany()->runFor($company, fn (): Product => Product::factory()->create($attributes));
}

/**
 * @param  array<string, mixed>  $attributes
 */
function draftIn(Company $company, array $attributes = []): SalesDocument
{
    return currentCompany()->runFor($company, fn (): SalesDocument => SalesDocument::factory()->create($attributes));
}

/**
 * @return list<class-string>
 */
function modelsIn(string $directory, string $namespace): array
{
    return collect(File::allFiles($directory))
        ->map(fn (SplFileInfo $file): string => $namespace.'\\'
            .str_replace(['/', '.php'], ['\\', ''], $file->getRelativePathname()))
        ->filter(fn (string $class): bool => is_subclass_of($class, Model::class)
            && ! (new ReflectionClass($class))->isAbstract())
        ->values()
        ->all();
}

/**
 * @return list<class-string>
 */
function unscopedCompanyModels(string $directory, string $namespace): array
{
    return collect(modelsIn($directory, $namespace))
        ->filter(fn (string $class): bool => Schema::hasColumn((new $class)->getTable(), 'company_id'))
        ->reject(fn (string $class): bool => in_array(BelongsToCompany::class, class_uses_recursive($class), true))
        ->values()
        ->all();
}
