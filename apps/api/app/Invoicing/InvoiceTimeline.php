<?php

namespace App\Invoicing;

use App\Enums\DocumentStatus;
use App\Models\AuditLog;
use App\Models\SalesDocument;
use App\MyInvois\UnclearCancellations;
use App\Tenancy\CompanyBuilder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;

/**
 * What happened to an issued invoice, from the audit log. Attempts to send it that follow each other are one event,
 * because there can be more than a thousand. Invoices from before 2026-12-29 have no attempts in the log.
 */
class InvoiceTimeline
{
    private const SENT = 'sent';

    private const CANCEL_REQUESTED = 'cancel_requested';

    private const CANCEL_NOT_SENT = 'cancel_not_sent';

    private const CANCELLED = 'cancelled';

    // What came before it was cancelled, and no longer matters then.
    private const CANCEL_ATTEMPTS = [self::CANCEL_REQUESTED, self::CANCEL_NOT_SENT, CancelOutcome::NOT_CANCELLED, UnclearCancellations::STOPPED];

    private const INVOICE_EVENTS = [
        'issued', self::SENT, 'send_requested', 'submitted', 'valid', 'invalid', 'rejected', 'needs_reconciliation',
        'corrected', ...self::CANCEL_ATTEMPTS, self::CANCELLED,
    ];

    private const PAYMENT_EVENTS = ['recorded', 'voided'];

    /**
     * @return list<array<string, mixed>>
     */
    public static function of(SalesDocument $invoice): array
    {
        $events = self::events($invoice);
        if ($invoice->status === DocumentStatus::Cancelled) {
            $events = self::withoutCancelRequests($events);
        }

        return array_values($events->map(self::shown(...))->all());
    }

    /**
     * Every event but an attempt starts a new position, so attempts with the same one follow each other.
     *
     * @return Collection<int, AuditLog>
     */
    private static function events(SalesDocument $invoice): Collection
    {
        $rows = AuditLog::query()
            ->where(fn (CompanyBuilder $either) => $either
                ->where(fn (CompanyBuilder $own) => $own
                    ->where('subject_type', 'invoice')->where('subject_id', $invoice->id)->whereIn('action', self::INVOICE_EVENTS))
                ->orWhere(fn (CompanyBuilder $payments) => $payments
                    ->where('subject_type', 'payment')->whereIn('subject_id', $invoice->payments->modelKeys())->whereIn('action', self::PAYMENT_EVENTS)))
            ->select('audit_logs.*')
            ->selectRaw('SUM(action <> ?) OVER (ORDER BY created_at, id) AS position', [self::SENT]);

        return AuditLog::query()
            ->fromSub($rows, 'audit_logs')
            ->select('action')
            ->selectRaw('ANY_VALUE(user_id) AS user_id, ANY_VALUE(subject_type) AS subject_type, ANY_VALUE(details) AS details')
            ->selectRaw('MIN(created_at) AS created_at, MAX(created_at) AS last_at, COUNT(*) AS attempts')
            ->groupBy('position', 'action')
            ->orderBy('position')
            ->orderByRaw('action = ?', [self::SENT])
            ->with('user:id,name')
            ->get();
    }

    /**
     * One line is enough once it is cancelled. When the app finished it, the line has the name of who asked for it.
     *
     * @param  Collection<int, AuditLog>  $events
     * @return Collection<int, AuditLog>
     */
    private static function withoutCancelRequests(Collection $events): Collection
    {
        $request = $events->where('action', self::CANCEL_REQUESTED)->last();
        $cancelled = $events->firstWhere('action', self::CANCELLED);
        // Missing in older rows, where the last request is the best guess.
        $wasRequested = $cancelled->details['was_requested'] ?? true;
        if ($cancelled !== null && $cancelled->user === null && $request !== null && $wasRequested) {
            $cancelled->setRelation('user', $request->user);
        }

        return $events->whereNotIn('action', self::CANCEL_ATTEMPTS);
    }

    /**
     * @return array<string, mixed>
     */
    private static function shown(AuditLog $event): array
    {
        $isPayment = $event->subject_type === 'payment';

        return [
            'type' => $isPayment ? "payment_{$event->action}" : $event->action,
            'at' => $event->created_at,
            'by' => $event->user?->name,
            ...($isPayment ? ['amount' => $event->details['amount'] ?? null] : []),
            ...($event->action === self::SENT ? [
                'attempts' => (int) $event->getAttribute('attempts'),
                'last_at' => Carbon::parse($event->getAttribute('last_at')),
            ] : []),
        ];
    }
}
