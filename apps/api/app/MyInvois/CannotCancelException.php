<?php

namespace App\MyInvois;

use App\Enums\DocumentType;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use RuntimeException;

/**
 * The document was not cancelled, or LHDN did not say whether it was. The message is written for the user.
 */
class CannotCancelException extends RuntimeException
{
    /**
     * @param  array<string, string>  $headers
     */
    private function __construct(string $message, private readonly int $status = Response::HTTP_CONFLICT, private readonly array $headers = [])
    {
        parent::__construct($message);
    }

    public static function draft(): self
    {
        return new self('A draft cannot be cancelled. Delete it instead.');
    }

    public static function withLhdn(DocumentType $type): self
    {
        return new self("This {$type->noun()} cannot be cancelled now, because LHDN may be receiving or checking it.");
    }

    public static function hasPayments(): self
    {
        return new self('This invoice has payments. Void them first, and then cancel the invoice.');
    }

    /**
     * @param  array<string|null>  $credits  the numbers of the credit notes
     * @param  array<string|null>  $debits  the numbers of the debit notes
     */
    public static function hasNotes(array $credits, array $debits): self
    {
        $numbers = [...$credits, ...$debits];
        $kind = $debits === [] ? 'credit' : 'debit';
        $notes = match (true) {
            $credits !== [] && $debits !== [] => 'credit and debit notes',
            count($numbers) === 1 => "a {$kind} note",
            default => "{$kind} notes",
        };

        return new self("This invoice has {$notes}. Cancel ".Arr::join($numbers, ', ', ' and ').' first, and then cancel the invoice.');
    }

    public static function inProgress(DocumentType $type): self
    {
        return new self("This {$type->noun()} is being cancelled. Check the status in a moment.");
    }

    public static function notConnected(): self
    {
        return new self('Connect this company to MyInvois first.');
    }

    public static function loginRefused(): self
    {
        return new self('LHDN refused the login details of this company. Replace them in the MyInvois connection, and then try again.');
    }

    public static function tooLate(DocumentType $type): self
    {
        return new self("LHDN allows cancelling only for 72 hours after it found the {$type->noun()} valid.");
    }

    public static function referenced(): self
    {
        return new self('LHDN has a credit or debit note for this invoice. Cancel that one first.');
    }

    public static function refused(DocumentType $type, ?string $message): self
    {
        return new self("LHDN refused to cancel this {$type->noun()}: {$message}");
    }

    public static function unavailable(): self
    {
        return new self('LHDN could not be reached, so nothing was changed. Try again later.', Response::HTTP_BAD_GATEWAY);
    }

    public static function unclear(DocumentType $type): self
    {
        return new self(
            "LHDN gave no clear answer, so the {$type->noun()} may be cancelled there. Check with LHDN in a few minutes.",
            Response::HTTP_BAD_GATEWAY,
        );
    }

    public static function notChecked(DocumentType $type): self
    {
        return new self("LHDN gave no clear answer about this {$type->noun()}. Try again later.", Response::HTTP_BAD_GATEWAY);
    }

    public static function tooMany(int $retryAfter): self
    {
        return new self(
            'LHDN is busy. Try again later.',
            Response::HTTP_TOO_MANY_REQUESTS,
            $retryAfter > 0 ? ['Retry-After' => (string) $retryAfter] : [],
        );
    }

    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage()], $this->status, $this->headers);
    }

    // It is part of normal use, so it does not belong in the error log.
    public function report(): bool
    {
        return true;
    }
}
