<?php

namespace App\Actions;

use App\Enums\DocumentType;
use App\Enums\InvoiceAlert;
use App\Jobs\SendInvoiceNotification;
use App\Models\AuditLog;
use App\Models\InvoiceNotification;
use App\Tenancy\CompanyBuilder;
use App\Tenancy\CurrentCompany;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Has an email sent to the person who issued the invoice or note, or who last corrected it. There is one for each attempt and
 * result, and trouble with it never changes the invoice or stops the sending.
 */
class NotifyIssuer
{
    private const RESPONSIBLE = ['issued', 'corrected'];

    // What starts an attempt.
    private const STARTS = [...self::RESPONSIBLE, 'send_requested'];

    // The audit log is ordered by microseconds, which a query would drop.
    private const MOMENT = 'Y-m-d H:i:s.u';

    public function __construct(private readonly CurrentCompany $currentCompany) {}

    /**
     * Call it where the invoice changes. Everything here happens after that is saved.
     */
    public function handle(string $invoiceId, InvoiceAlert $alert): void
    {
        // Taken now, because right after the invoice is saved somebody could already start the next attempt.
        $moment = now()->format(self::MOMENT);

        DB::afterCommit(fn () => rescue(fn () => $this->notify($invoiceId, $alert, $moment)));
    }

    private function notify(string $invoiceId, InvoiceAlert $alert, string $moment): void
    {
        $attempt = $this->latest(self::STARTS, $invoiceId, $moment);
        $user = $this->latest(self::RESPONSIBLE, $invoiceId, $moment)?->user;
        if ($attempt === null || $user?->belongsToCompany($this->currentCompany->get()) !== true) {
            return;
        }

        $notification = (new InvoiceNotification)->forceFill([
            'sales_document_id' => $invoiceId, 'user_id' => $user->id, 'audit_log_id' => $attempt->id, 'result' => $alert,
        ]);
        try {
            $notification->save();
        } catch (UniqueConstraintViolationException) {
            // It was already sent, or another worker sends it right now.
            return;
        }

        SendInvoiceNotification::dispatchAndNote($notification->company_id, $notification->id);
    }

    /**
     * @param  list<string>  $actions
     */
    private function latest(array $actions, string $invoiceId, string $moment): ?AuditLog
    {
        return AuditLog::query()
            ->where(fn (CompanyBuilder $invoice) => $invoice->whereIn('subject_type', DocumentType::cases())->where('subject_id', $invoiceId))
            ->whereIn('action', $actions)
            ->where('created_at', '<=', $moment)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();
    }
}
