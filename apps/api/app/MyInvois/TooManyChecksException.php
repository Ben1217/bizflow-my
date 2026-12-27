<?php

namespace App\MyInvois;

use RuntimeException;

/**
 * LHDN must not be asked about a TIN again for some time.
 */
class TooManyChecksException extends RuntimeException
{
    public function __construct(public readonly int $retryAfter)
    {
        parent::__construct('Too many TIN checks.');
    }
}
