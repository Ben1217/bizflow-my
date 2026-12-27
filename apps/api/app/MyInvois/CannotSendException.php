<?php

namespace App\MyInvois;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use RuntimeException;

/**
 * The user asked to send an invoice that cannot be sent now. The message is written for the user.
 */
class CannotSendException extends RuntimeException
{
    public static function draft(): self
    {
        return new self('Issue this invoice first. A draft cannot be sent to LHDN.');
    }

    public static function cancelled(): self
    {
        return new self('This invoice is cancelled, so it cannot be sent to LHDN.');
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
