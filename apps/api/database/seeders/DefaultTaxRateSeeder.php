<?php

namespace Database\Seeders;

use App\Actions\CopyDefaultTaxRates;
use App\Models\Company;
use App\Models\TaxRate;
use App\Tenancy\CurrentCompany;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * The default tax rates. A new company gets its copy when it is created, see Company::booted().
 * Running this seeder adds them to companies that have no tax rates yet.
 *
 * Sources, all read on 2026-12-25:
 *
 * Tax type codes, LHDN:
 * - https://sdk.myinvois.hasil.gov.my/codes/tax-types/
 *
 * Service tax 8%, or 6% for the services in the First Schedule, Royal Malaysian Customs Department:
 * - https://mysst.customs.gov.my/background/
 * - https://mysst.customs.gov.my/sst-orders/ which lists the Service Tax (Rate of Tax) Order 2018 [P.U. (A) 213/2018]
 *   and its amendments P.U. (A) 173/2025, 125/2026 (rental, 6% from 2026-01-01)
 *   and 429/2026 (aged person care, 6% from 2027-01-01)
 *
 * Sales tax 10%, or 5% for the goods in the First Schedule, Royal Malaysian Customs Department:
 * - https://mysst.customs.gov.my/faq-sales-tax/
 * - https://mysst.customs.gov.my/faq-transition-of-sales-tax-rate-changes-2025/
 * - https://mysst.customs.gov.my/sst-orders/ which lists the Sales Tax (Rate of Sales Tax) (Amendment) Order 2026
 *   [P.U. (A) 281/2026], the latest change to the Order of 2025 [P.U. (A) 170/2025]
 *
 * There is no default exempt rate, because its reason depends on the exemption the company really has.
 */
class DefaultTaxRateSeeder extends Seeder
{
    public const RATES = [
        ['name' => 'Sales Tax 10%', 'tax_type_code' => '01', 'percentage' => '10.00', 'is_exempt' => false],
        ['name' => 'Sales Tax 5%', 'tax_type_code' => '01', 'percentage' => '5.00', 'is_exempt' => false],
        ['name' => 'Service Tax 8%', 'tax_type_code' => '02', 'percentage' => '8.00', 'is_exempt' => false],
        ['name' => 'Service Tax 6%', 'tax_type_code' => '02', 'percentage' => '6.00', 'is_exempt' => false],
        ['name' => 'Not Applicable', 'tax_type_code' => '06', 'percentage' => '0.00', 'is_exempt' => false],
    ];

    public function run(CurrentCompany $currentCompany, CopyDefaultTaxRates $copyDefaultTaxRates): void
    {
        DB::transaction(function () use ($currentCompany, $copyDefaultTaxRates): void {
            Company::query()->each(function (Company $company) use ($currentCompany, $copyDefaultTaxRates): void {
                if ($currentCompany->runFor($company, fn (): bool => TaxRate::query()->doesntExist())) {
                    $copyDefaultTaxRates->handle($company);
                }
            });
        });
    }
}
