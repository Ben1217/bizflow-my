<?php

namespace App\Tenancy;

use LogicException;

class NoCurrentCompanyException extends LogicException
{
    protected $message = 'No current company is set, so company data cannot be read or written.';
}
