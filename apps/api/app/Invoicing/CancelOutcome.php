<?php

namespace App\Invoicing;

use App\Enums\DocumentStatus;
use App\Models\AuditLog;
use App\Models\SalesDocument;
use App\MyInvois\UnclearCancellations;

/**
 * What the app found out about the last request to cancel a document that is still valid, for its page. A note has no history there, and nobody may
 * have got the email.
 */
class CancelOutcome
{
    public const NOT_CANCELLED = 'not_cancelled';

    /**
     * @return array{type: string, at: mixed}|null null when nothing was found out, or a newer request was made since
     */
    public static function of(SalesDocument $document): ?array
    {
        if ($document->status !== DocumentStatus::Valid) {
            return null;
        }

        $last = AuditLog::query()
            ->where('subject_type', $document->type)
            ->where('subject_id', $document->id)
            ->whereIn('action', ['cancel_requested', self::NOT_CANCELLED, UnclearCancellations::STOPPED])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();

        return $last === null || $last->action === 'cancel_requested' ? null : ['type' => $last->action, 'at' => $last->created_at];
    }
}
