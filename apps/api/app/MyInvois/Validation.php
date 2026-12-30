<?php

namespace App\MyInvois;

use Carbon\CarbonInterface;

/**
 * What LHDN says about a document that it took before.
 */
readonly class Validation
{
    /**
     * @param  list<array{code: string|null, message: string}>  $errors
     */
    public function __construct(
        public ValidationKind $kind,
        public ?CarbonInterface $validatedAt = null,
        public ?string $longId = null,
        public array $errors = [],
        public int $retryAfter = 0,
        public ?CarbonInterface $cancelledAt = null,
        public ?string $cancelReason = null,
        // Whether LHDN gets too many requests now. That is no failure, and retryAfter says how long to wait.
        public bool $isBusy = false,
    ) {}
}
