<?php

namespace App\MyInvois;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use RuntimeException;

/**
 * The invoice was not cancelled, or LHDN did not say whether it was. The message is written for the user.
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

    public static function withLhdn(): self
    {
        return new self('This invoice cannot be cancelled now, because LHDN may be receiving or checking it.');
    }

    public static function hasPayments(): self
    {
        return new self('This invoice has payments. Void them first, and then cancel the invoice.');
    }

    /**
     * @param  array<string|null>  $numbers
     */
    public static function hasCreditNotes(array $numbers): self
    {
        $notes = count($numbers) === 1 ? 'a credit note' : 'credit notes';

        return new self("This invoice has {$notes}. Cancel ".Arr::join($numbers, ', ', ' and ').' first, and then cancel the invoice.');
    }

    public static function inProgress(): self
    {
        return new self('This invoice is being cancelled. Check the status in a moment.');
    }

    public static function notConnected(): self
    {
        return new self('Connect this company to MyInvois first.');
    }

    public static function loginRefused(): self
    {
        return new self('LHDN refused the login details of this company. Replace them in the MyInvois connection, and then try again.');
    }

    public static function tooLate(): self
    {
        return new self('LHDN allows cancelling only for 72 hours after it found the invoice valid.');
    }

    public static function referenced(): self
    {
        return new self('LHDN has a credit or debit note for this invoice. Cancel that one first.');
    }

    public static function refused(?string $message): self
    {
        return new self("LHDN refused to cancel this invoice: {$message}");
    }

    public static function unavailable(): self
    {
        return new self('LHDN could not be reached, so nothing was changed. Try again later.', Response::HTTP_BAD_GATEWAY);
    }

    public static function unclear(): self
    {
        return new self('LHDN gave no clear answer, so the invoice may be cancelled there. Check with LHDN in a few minutes.', Response::HTTP_BAD_GATEWAY);
    }

    public static function notChecked(): self
    {
        return new self('LHDN gave no clear answer about this invoice. Try again later.', Response::HTTP_BAD_GATEWAY);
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
