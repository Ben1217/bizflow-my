<?php

namespace App\MyInvois;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use RuntimeException;

/**
 * The user asked for something that needs a job, and no job could be queued, because Redis is down. What could be saved is
 * saved. The message is written for the user, and says what the watchdog does, see WaitingInvoices.
 */
class QueueUnavailableException extends RuntimeException
{
    public static function notSent(): self
    {
        return new self('The app cannot send this invoice right now. It is saved and waiting, and the app tries again by itself, normally within '
            .WaitingInvoices::MINUTES_UNTIL_RESUMED.' minutes. You can also try again now.');
    }

    public static function checkedLater(): self
    {
        return new self('LHDN has this invoice, but there is no final result yet. The app asks again by itself, but up to '
            .WaitingInvoices::MINUTES_UNTIL_RESUMED.' minutes later than planned. You can also check again now.');
    }

    public static function notCheckedAgain(): self
    {
        return new self('LHDN has this invoice, but there is no final result yet. The app no longer asks by itself, because a day has passed. '
            .'Check again in a few minutes.');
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
