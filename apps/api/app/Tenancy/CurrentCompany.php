<?php

namespace App\Tenancy;

use App\Models\Company;
use Closure;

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
     * Works for one company for the length of the callback, then goes back to the company before it, if any.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    public function runFor(Company $company, Closure $callback): mixed
    {
        $previous = $this->company;
        $this->company = $company;

        try {
            return $callback();
        } finally {
            $this->company = $previous;
        }
    }

    public function isSet(): bool
    {
        return $this->company !== null;
    }

    /**
     * @throws NoCurrentCompanyException
     */
    public function get(): Company
    {
        return $this->company ?? throw new NoCurrentCompanyException;
    }
}
