<?php

namespace App\Actions;

use App\Enums\DocumentStatus;
use App\Models\AuditLog;
use App\Models\CreditNote;
use App\Models\DebitNote;
use App\Models\Note;
use App\Models\SalesDocument;
use App\Models\User;
use App\Stock\InvoiceStock;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * The only place that makes an invoice, credit note or debit note cancelled. Its status, its stock and the audit log change together, or not at
 * all. Doing it twice changes nothing.
 */
class FinishCancellation
{
    // MySQL cancels one of two transactions that wait for each other, and trying again is then enough.
    private const ATTEMPTS = 3;

    public function __construct(
        private readonly InvoiceStock $invoiceStock,
        private readonly NotifyIssuer $notifyIssuer,
    ) {}

    /**
     * @param  string|null  $reason  null when nobody told it
     * @param  User|null  $user  none when the app found out by itself
     * @param  User|null  $viewer  who made the app look, when that was a person
     */
    public function handle(SalesDocument $document, ?string $reason, CarbonInterface $cancelledAt, ?User $user, ?User $viewer = null): void
    {
        DB::transaction(function () use ($document, $reason, $cancelledAt, $user, $viewer): void {
            $invoice = $document->lockAgain();
            if ($invoice->status === DocumentStatus::Cancelled) {
                return;
            }

            // LHDN had it, so it is already cancelled there. What the app thinks of that no longer matters.
            $isCertain = in_array($invoice->status, [DocumentStatus::Submitted, DocumentStatus::Valid], true);
            // Otherwise somebody did it on LHDN's website.
            $wasRequested = $user !== null || $invoice->cancel_requested_at !== null;
            $invoice->forceFill([
                'status' => DocumentStatus::Cancelled,
                // The version of an invoice counts what it says, and cancelling does not change that.
                'version' => $invoice->version + ($invoice instanceof Note ? 1 : 0),
                'cancel_reason' => $reason,
                'cancel_requested_at' => null,
                'cancelled_at' => $cancelledAt,
            ])->save();
            // Nothing asks LHDN about it any more.
            $invoice->submissions()->update(['problem' => null, 'retry_at' => null]);
            $this->undoStock($invoice, $isCertain, $user);
            AuditLog::ofDocument(DocumentStatus::Cancelled->value, $invoice, $user, ['was_requested' => $wasRequested]);
            $this->notifyIssuer->thatItIsCancelled($invoice->id, $user ?? $viewer);
        }, self::ATTEMPTS);
    }

    /**
     * @param  bool  $isCertain  whether it happens even when the returned goods of a credit note are gone
     */
    private function undoStock(SalesDocument $document, bool $isCertain, ?User $user): void
    {
        if ($document instanceof CreditNote) {
            // A cancelled invoice no longer holds any goods, so the ones that came back stay in stock.
            if ($document->invoice?->status !== DocumentStatus::Cancelled) {
                $this->invoiceStock->takeBackGoods($document, $isCertain, $user);
            }
        } elseif (! $document instanceof DebitNote) {
            $this->invoiceStock->returnAll($document, $user);
        }
    }
}
