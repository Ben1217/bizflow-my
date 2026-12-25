<?php

namespace App\Invoicing;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use RuntimeException;

/**
 * The draft is not what the user saw. The message is written for the user, and the reason for the screen.
 */
class DraftConflictException extends RuntimeException
{
    private function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }

    public static function staleVersion(): self
    {
        return new self(
            'stale_version',
            'This invoice was changed somewhere else. Load the newer version to continue.',
        );
    }

    public static function notDraft(): self
    {
        return new self('not_draft', 'This invoice is no longer a draft, so it cannot be changed or deleted.');
    }

    public function render(): JsonResponse
    {
        return response()->json(
            ['message' => $this->getMessage(), 'reason' => $this->reason],
            Response::HTTP_CONFLICT,
        );
    }

    // A conflict is part of normal use, so it does not belong in the error log.
    public function report(): bool
    {
        return true;
    }
}
