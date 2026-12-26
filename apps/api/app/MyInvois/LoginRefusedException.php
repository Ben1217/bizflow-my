<?php

namespace App\MyInvois;

use RuntimeException;

/**
 * LHDN does not accept these details, so trying them again does not help.
 */
class LoginRefusedException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('LHDN refused the client ID or the client secret.');
    }
}
