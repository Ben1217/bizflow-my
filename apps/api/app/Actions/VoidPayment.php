<?php

namespace App\Actions;

use App\Models\AuditLog;
use App\Models\Payment;
use App\Models\SalesDocument;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Takes back a payment that was recorded by mistake. It stays in the history, but no longer counts.
 */
class VoidPayment
{
    // MySQL cancels one of two transactions that wait for each other, and trying again is then enough.
    private const ATTEMPTS = 3;

    public function handle(SalesDocument $document, Payment $payment, User $user): SalesDocument
    {
        return DB::transaction(function () use ($document, $payment, $user): SalesDocument {
            // The same lock as in RecordPayment, so that a payment at the same moment sees the right balance.
            $invoice = SalesDocument::query()->lockForUpdate()->findOrFail($document->id);
            $current = Payment::query()->where('sales_document_id', $invoice->id)->findOrFail($payment->id);

            // Asking twice is not a mistake: the payment is voided either way.
            if ($current->voided_at === null) {
                $current->forceFill(['voided_at' => now(), 'voided_by' => $user->id])->save();
                AuditLog::ofPayment('voided', $current, $user);
            }

            return $invoice->load(SalesDocument::SHOWN_RELATIONS);
        }, self::ATTEMPTS);
    }
}
