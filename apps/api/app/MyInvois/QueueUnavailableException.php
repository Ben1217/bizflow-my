<?php

namespace App\MyInvois;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use RuntimeException;

/**
 * The user asked to send an invoice, and it is saved as waiting, but no job could be queued, because Redis is down. The
 * watchdog queues it later. The message is written for the user.
 */
class QueueUnavailableException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The app cannot send this invoice right now. It is saved and waiting, and the app tries again by itself in a few minutes. You can also try again now.');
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
