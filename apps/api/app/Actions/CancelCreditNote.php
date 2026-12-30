<?php

namespace App\Actions;

use App\Enums\DocumentStatus;
use App\Invoicing\CreditNoteRefusedException;
use App\Models\AuditLog;
use App\Models\CreditNote;
use App\Models\SalesDocument;
use App\Models\User;
use App\Stock\InvoiceStock;
use Illuminate\Support\Facades\DB;

/**
 * Cancels a credit note that LHDN does not have. Its amounts no longer count from then on, because the balance and the
 * limits are always worked out from the active ones. It stays visible and keeps its number.
 */
class CancelCreditNote
{
    // MySQL cancels one of two transactions that wait for each other, and trying again is then enough.
    private const ATTEMPTS = 3;

    public function __construct(private readonly InvoiceStock $invoiceStock) {}

    /**
     * @throws CreditNoteRefusedException when the returned goods are no longer in stock, and then nothing changes
     */
    public function handle(CreditNote $document, string $reason, User $user): CreditNote
    {
        return DB::transaction(function () use ($document, $reason, $user): CreditNote {
            // The invoice first, as everywhere else, so that a payment or another credit note waits for this.
            $invoice = SalesDocument::query()->lockForUpdate()->findOrFail($document->original_document_id);
            $note = CreditNote::query()->lockForUpdate()->findOrFail($document->id);

            // Asking twice is not a mistake: the note is cancelled either way.
            if ($note->status !== DocumentStatus::Cancelled) {
                $this->cancel($note, $invoice, $reason, $user);
            }

            return $note->load(CreditNote::SHOWN_RELATIONS);
        }, self::ATTEMPTS);
    }

    private function cancel(CreditNote $note, SalesDocument $invoice, string $reason, User $user): void
    {
        $note->forceFill([
            'status' => DocumentStatus::Cancelled,
            'version' => $note->version + 1,
            'cancel_reason' => $reason,
            'cancelled_at' => now(),
        ])->save();

        // A cancelled invoice no longer holds any goods, so the ones that came back stay in stock.
        if ($invoice->status !== DocumentStatus::Cancelled) {
            $this->invoiceStock->takeBackGoods($note, $user);
        }
        AuditLog::ofCreditNote('cancelled', $note, $user);
    }
}
