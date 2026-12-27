<?php

namespace App\MyInvois;

/**
 * What LHDN answered when it was asked to cancel a document.
 */
readonly class Cancellation
{
    /**
     * @param  string|null  $message  why LHDN refused, in its own words
     */
    public function __construct(public CancellationKind $kind, public ?string $message = null, public int $retryAfter = 0) {}
}
