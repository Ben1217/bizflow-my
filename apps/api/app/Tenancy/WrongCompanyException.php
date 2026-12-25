<?php

namespace App\Tenancy;

use LogicException;

class WrongCompanyException extends LogicException
{
    protected $message = 'This record belongs to a company other than the current one.';
}
