<?php

use App\Enums\TaxType;
use App\Models\Company;
use App\Models\TaxRate;
use App\Tenancy\NoCurrentCompanyException;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DefaultTaxRateSeeder;
use Database\Seeders\SecondCompanySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

const DEFAULT_RATES = [
    ['Not Applicable', '06', '0.00'],
    ['Sales Tax 10%', '01', '10.00'],
    ['Sales Tax 5%', '01', '5.00'],
    ['Service Tax 6%', '02', '6.00'],
    ['Service Tax 8%', '02', '8.00'],
];

/**
 * @return list<array{string, string, string}>
 */
function savedRates(Company $company): array
{
    return DB::table('tax_rates')->where('company_id', $company->id)->orderBy('name')->get()
        ->map(fn (stdClass $rate): array => [$rate->name, $rate->tax_type_code, $rate->percentage])
        ->all();
}

test('every new company gets its own copy of the default tax rates', function () {
    $company = Company::factory()->create();
    $otherCompany = Company::factory()->create();

    currentCompany()->runFor($company, fn () => TaxRate::query()->update(['percentage' => 1]));

    expect(savedRates($otherCompany))->toBe(DEFAULT_RATES)
        ->and(savedRates($company))->toHaveCount(5)->not->toBe(DEFAULT_RATES);
});

test('creating a company leaves the current company as it was', function () {
    $company = Company::factory()->create();
    expect(fn () => currentCompany()->get())->toThrow(NoCurrentCompanyException::class);

    currentCompany()->set($company);
    Company::factory()->create();

    expect(currentCompany()->get())->toBe($company);
});

test('changing a company does not copy the rates again', function () {
    $company = Company::factory()->create();

    $company->update(['name' => 'New name']);

    expect(savedRates($company))->toHaveCount(5);
});

test('seeded companies get the default tax rates, and seeding again adds nothing', function () {
    $this->seed(DatabaseSeeder::class);
    $this->seed(SecondCompanySeeder::class);
    $this->seed(DatabaseSeeder::class);

    expect(Company::count())->toBe(2);
    Company::all()->each(fn (Company $company) => expect(savedRates($company))->toBe(DEFAULT_RATES));
});

test('the seeder only fills companies without tax rates', function () {
    $older = Company::factory()->create();
    $customised = Company::factory()->create();
    DB::table('tax_rates')->delete();
    taxRateIn($customised, ['name' => 'Own rate']);

    $this->seed(DefaultTaxRateSeeder::class);

    expect(savedRates($older))->toBe(DEFAULT_RATES)
        ->and(savedRates($customised))->toBe([['Own rate', '02', '8.00']]);
});

test('every default uses a code from the LHDN list', function () {
    expect(array_filter(DefaultTaxRateSeeder::RATES, fn (array $rate): bool => TaxType::tryFrom($rate['tax_type_code']) === null))
        ->toBe([]);
});
