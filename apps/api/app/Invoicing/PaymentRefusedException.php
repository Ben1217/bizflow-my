<?php

namespace App\Invoicing;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use RuntimeException;

/**
 * The payment does not fit what is saved now. The message is written for the user, and the reason for the screen.
 */
class PaymentRefusedException extends RuntimeException
{
    private function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }

    public static function notIssued(): self
    {
        return new self('not_issued', 'This invoice is still a draft. Issue it before you record a payment.');
    }

    public static function cancelled(): self
    {
        return new self('cancelled', 'This invoice is cancelled, or LHDN was asked to cancel it, so it cannot be paid.');
    }

    public static function keyUsed(): self
    {
        return new self(
            'key_used',
            'This payment was already recorded with other details. Reload the page to see it before you try again.',
        );
    }

    public function render(): JsonResponse
    {
        return response()->json(
            ['message' => $this->getMessage(), 'reason' => $this->reason],
            Response::HTTP_CONFLICT,
        );
    }

    // A refusal is part of normal use, so it does not belong in the error log.
    public function report(): bool
    {
        return true;
    }
}
