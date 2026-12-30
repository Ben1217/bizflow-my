<?php

namespace App\Invoicing;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use RuntimeException;

/**
 * The credit note does not fit what is saved now. The message is written for the user, and the reason for the screen.
 */
class CreditNoteRefusedException extends RuntimeException
{
    private function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }

    public static function notValid(): self
    {
        return new self('not_valid', 'Only an invoice that LHDN found valid can have a credit note.');
    }

    public static function beingCancelled(): self
    {
        return new self('being_cancelled', 'LHDN was asked to cancel this invoice, so it cannot have a credit note. Check its status first.');
    }

    public static function keyUsed(): self
    {
        return new self(
            'key_used',
            'This request was already used for something else. Reload the page to see it before you try again.',
        );
    }

    /**
     * @param  list<string>  $shortages  a sentence for each product
     */
    public static function goodsAreGone(array $shortages): self
    {
        return new self(
            'not_enough_stock',
            'This credit note cannot be cancelled, because its returned goods are no longer in stock. '
                .implode(' ', $shortages).' Add stock or do a stocktake, and then try again.',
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
