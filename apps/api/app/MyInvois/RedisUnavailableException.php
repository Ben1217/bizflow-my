<?php

namespace App\MyInvois;

use App\Enums\DocumentType;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use RuntimeException;

/**
 * The user asked for something that needs Redis, and it is down: it has the jobs, and the login tokens for LHDN. The message
 * is written for the user, and says what the watchdog does, see WaitingInvoices.
 */
class RedisUnavailableException extends RuntimeException
{
    public static function notSent(DocumentType $type): self
    {
        return new self("The app cannot send this {$type->noun()} right now. It is saved and waiting, and the app tries again by itself, normally within "
            .WaitingInvoices::MINUTES_UNTIL_RESUMED.' minutes. You can also try again now.');
    }

    public static function checkedLater(DocumentType $type): self
    {
        return new self(self::noResult($type).'The app asks again by itself, but up to '
            .WaitingInvoices::MINUTES_UNTIL_RESUMED.' minutes later than planned. You can also check again now.');
    }

    public static function notCheckedAgain(DocumentType $type): self
    {
        return new self(self::noResult($type).'The app no longer asks by itself, so check again in a few minutes.');
    }

    public static function validNotChecked(DocumentType $type): self
    {
        return new self("The app cannot ask LHDN right now. Nothing has changed, and this {$type->noun()} is still valid here. Check again in a few minutes.");
    }

    public static function notCancelled(DocumentType $type): self
    {
        return new self("The app cannot ask LHDN right now, so nothing has changed. Try to cancel this {$type->noun()} again in a few minutes.");
    }

    public static function tinNotChecked(): self
    {
        return new self('The app cannot ask LHDN about the TIN right now, so the result has not changed. Check it again in a few minutes.');
    }

    private static function noResult(DocumentType $type): string
    {
        return "The app cannot get the result from LHDN right now. LHDN already has this {$type->noun()}, so do not send or issue it again. ";
    }

    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage()], Response::HTTP_SERVICE_UNAVAILABLE);
    }

    // The reason is already in the error log.
    public function report(): bool
    {
        return true;
    }
}
