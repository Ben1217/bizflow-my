<?php

namespace App\Actions;

use App\Models\Company;
use App\Models\TaxRate;
use App\Tenancy\CurrentCompany;
use Database\Seeders\DefaultTaxRateSeeder;

/**
 * Gives a company its own copy of the default tax rates, so it can change them without affecting others.
 */
class CopyDefaultTaxRates
{
    public function __construct(private readonly CurrentCompany $currentCompany) {}

    public function handle(Company $company): void
    {
        $this->currentCompany->runFor($company, function () use ($company): void {
            foreach (DefaultTaxRateSeeder::RATES as $rate) {
                // The company is named here, because seeders may switch off the event that fills it in.
                (new TaxRate($rate))->company()->associate($company)->save();
            }
        });
    }
}
