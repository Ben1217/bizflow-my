<?php

namespace App\MyInvois;

use RuntimeException;
use Throwable;

/**
 * LHDN gave no useful answer, which says nothing about the request. It may work later.
 */
class MyInvoisUnavailableException extends RuntimeException
{
    /**
     * @param  int|null  $busyFor  how many seconds to wait when LHDN gets too many requests, or null for other trouble
     */
    public function __construct(string $message = '', ?Throwable $previous = null, public readonly ?int $busyFor = null)
    {
        parent::__construct($message, previous: $previous);
    }
}
