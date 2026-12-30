<?php

namespace App\MyInvois;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use RuntimeException;

/**
 * The user asked for something that needs Redis, and it is down: it has the jobs, and the login tokens for LHDN. The message
 * is written for the user, and says what the watchdog does, see WaitingInvoices.
 */
class RedisUnavailableException extends RuntimeException
{
    private const NO_RESULT = 'The app cannot get the result from LHDN right now. LHDN already has this invoice, so do not send or issue it again. ';

    public static function notSent(): self
    {
        return new self('The app cannot send this invoice right now. It is saved and waiting, and the app tries again by itself, normally within '
            .WaitingInvoices::MINUTES_UNTIL_RESUMED.' minutes. You can also try again now.');
    }

    public static function checkedLater(): self
    {
        return new self(self::NO_RESULT.'The app asks again by itself, but up to '
            .WaitingInvoices::MINUTES_UNTIL_RESUMED.' minutes later than planned. You can also check again now.');
    }

    public static function notCheckedAgain(): self
    {
        return new self(self::NO_RESULT.'The app no longer asks by itself, so check again in a few minutes.');
    }

    public static function validNotChecked(): self
    {
        return new self('The app cannot ask LHDN right now. Nothing has changed, and this invoice is still valid here. Check again in a few minutes.');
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
