<?php

namespace App\Tenancy;

use LogicException;

class WrongCompanyException extends LogicException
{
    protected $message = 'This record does not belong to the current company.';
}
