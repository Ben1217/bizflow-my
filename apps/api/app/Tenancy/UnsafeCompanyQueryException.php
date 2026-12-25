<?php

namespace App\Tenancy;

use LogicException;

class UnsafeCompanyQueryException extends LogicException
{
    public function __construct(string $method)
    {
        parent::__construct("{$method}() cannot be limited to one company, so it is not allowed on company data.");
    }
}
