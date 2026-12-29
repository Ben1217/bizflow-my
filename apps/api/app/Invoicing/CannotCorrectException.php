<?php

namespace App\Invoicing;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use RuntimeException;

/**
 * The invoice cannot be corrected as it is now. The message is written for the user, and the reason for the screen.
 */
class CannotCorrectException extends RuntimeException
{
    private function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }

    public static function staleVersion(): self
    {
        return new self('stale_version', 'This invoice was changed somewhere else. Load the newer version to continue.');
    }

    public static function notRefused(): self
    {
        return new self('not_refused', 'Only an invoice that LHDN found invalid or rejected can be corrected.');
    }

    public static function beingSent(): self
    {
        return new self('being_sent', 'This invoice is still being sent to LHDN. Try again in a few minutes.');
    }

    public static function beingCancelled(): self
    {
        return new self('being_cancelled', 'LHDN was asked to cancel this invoice, so it cannot be corrected.');
    }

    public function render(): JsonResponse
    {
        return response()->json(
            ['message' => $this->getMessage(), 'reason' => $this->reason],
            Response::HTTP_CONFLICT,
        );
    }

    // A conflict is part of normal use, so it does not belong in the error log.
    public function report(): bool
    {
        return true;
    }
}
