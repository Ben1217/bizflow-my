<?php

namespace Tests\Support;

use App\Models\Company;
use App\Models\Customer;
use App\Tenancy\CurrentCompany;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * A job that reads records of a company. Without a company ID it forgets to say which company it works for.
 */
class CountCustomers implements ShouldQueue
{
    use Queueable;

    /** @var list<int> */
    public static array $counts = [];

    public function __construct(private readonly ?string $companyId) {}

    public function handle(CurrentCompany $currentCompany): void
    {
        if ($this->companyId !== null) {
            // Not runFor(), which tidies up. The next job must be safe even when this one leaves its company behind.
            $currentCompany->set(Company::query()->findOrFail($this->companyId));
        }

        self::$counts[] = Customer::query()->count();
    }
}
