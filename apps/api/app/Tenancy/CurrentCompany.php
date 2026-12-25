<?php

namespace App\Tenancy;

use App\Models\Company;

/**
 * Holds the company that the running request or job works for.
 */
class CurrentCompany
{
    private ?Company $company = null;

    public function set(Company $company): void
    {
        $this->company = $company;
    }

    public function clear(): void
    {
        $this->company = null;
    }

    /**
     * @throws NoCurrentCompanyException
     */
    public function get(): Company
    {
        return $this->company ?? throw new NoCurrentCompanyException;
    }
}
