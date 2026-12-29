<?php

namespace App\Actions;

use App\Enums\DocumentStatus;
use App\Models\AuditLog;
use App\Models\SalesDocument;
use App\Models\User;
use App\Stock\InvoiceStock;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * The only place that makes an invoice cancelled. Its status, its stock and the audit log change together, or not at
 * all. Doing it twice changes nothing.
 */
class FinishCancellation
{
    // MySQL cancels one of two transactions that wait for each other, and trying again is then enough.
    private const ATTEMPTS = 3;

    public function __construct(private readonly InvoiceStock $invoiceStock) {}

    /**
     * @param  string|null  $reason  null when nobody told it
     * @param  User|null  $user  none when the app found out by itself
     */
    public function handle(string $invoiceId, ?string $reason, CarbonInterface $cancelledAt, ?User $user): void
    {
        DB::transaction(function () use ($invoiceId, $reason, $cancelledAt, $user): void {
            $invoice = SalesDocument::query()->lockForUpdate()->findOrFail($invoiceId);
            if ($invoice->status === DocumentStatus::Cancelled) {
                return;
            }

            // Otherwise somebody did it on LHDN's website.
            $wasRequested = $user !== null || $invoice->cancel_requested_at !== null;
            $invoice->forceFill([
                'status' => DocumentStatus::Cancelled,
                'cancel_reason' => $reason,
                'cancel_requested_at' => null,
                'cancelled_at' => $cancelledAt,
            ])->save();
            // Nothing asks LHDN about it any more.
            $invoice->submissions()->update(['problem' => null, 'retry_at' => null]);
            $this->invoiceStock->returnAll($invoice, $user);
            AuditLog::ofInvoice(DocumentStatus::Cancelled->value, $invoice, $user, ['was_requested' => $wasRequested]);
        }, self::ATTEMPTS);
    }
}
