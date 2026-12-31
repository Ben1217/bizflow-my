<?php

namespace App\MyInvois;

use App\Enums\DocumentType;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use RuntimeException;

/**
 * The user asked to send a document that cannot be sent now. The message is written for the user.
 */
class CannotSendException extends RuntimeException
{
    public static function draft(): self
    {
        return new self('Issue this invoice first. A draft cannot be sent to LHDN.');
    }

    public static function cancelled(DocumentType $type): self
    {
        return new self("This {$type->noun()} is cancelled, so it cannot be sent to LHDN.");
    }

    public static function refusedNote(DocumentType $type): self
    {
        return new self("LHDN refused this {$type->noun()}. Cancel it, and then issue a new one.");
    }

    public static function invoiceCancelled(DocumentType $type, string $number): self
    {
        return new self("Invoice {$number} is cancelled, so its {$type->noun()} cannot be sent to LHDN.");
    }

    public static function notConnected(): self
    {
        return new self('Connect this company to MyInvois first.');
    }

    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage()], Response::HTTP_CONFLICT);
    }

    // It is part of normal use, so it does not belong in the error log.
    public function report(): bool
    {
        return true;
    }
}
