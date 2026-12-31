<?php

namespace App\Invoicing;

use App\Enums\DocumentType;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use RuntimeException;

/**
 * The credit or debit note does not fit what is saved now. The message is written for the user, and the reason for the screen.
 */
class NoteRefusedException extends RuntimeException
{
    private function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }

    public static function notValid(DocumentType $type): self
    {
        return new self('not_valid', "Only an invoice that LHDN found valid can have a {$type->noun()}.");
    }

    public static function beingCancelled(DocumentType $type): self
    {
        return new self('being_cancelled', "LHDN was asked to cancel this invoice, so it cannot have a {$type->noun()}. Check its status first.");
    }

    public static function notConnected(DocumentType $type): self
    {
        return new self('not_connected', "Connect this company to MyInvois first, because the {$type->noun()} is sent to LHDN.");
    }

    /**
     * @param  string  $number  of a debit note that may be cancelled at LHDN
     */
    public static function unclear(string $number): self
    {
        return new self(
            'being_cancelled',
            "LHDN was asked to cancel {$number}, and it is not clear yet whether it did. "
                ."Open {$number} and check with LHDN first, and then try again.",
        );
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

    /**
     * @param  array<string|null>  $numbers  of the credit notes whose price included the debit note
     */
    public static function partOfAPrice(array $numbers): self
    {
        $credits = Arr::join($numbers, ', ', ' and ');

        return new self(
            'already_credited',
            "This debit note cannot be cancelled, because its amount is part of the price in {$credits}. "
                ."Cancel {$credits} first, and then try again.",
        );
    }

    /**
     * @param  array<string|null>  $numbers  of the credit notes for the same lines
     */
    public static function alreadyCredited(array $numbers): self
    {
        return new self(
            'already_credited',
            'This debit note cannot be cancelled, because more was credited than the invoice would then allow. '
                .'Cancel a credit note first ('.implode(', ', $numbers).'), and then try again.',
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
