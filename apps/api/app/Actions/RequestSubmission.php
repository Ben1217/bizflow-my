<?php

namespace App\Actions;

use App\Enums\DocumentStatus;
use App\Enums\SubmissionStatus;
use App\Jobs\SubmitInvoice;
use App\Models\AuditLog;
use App\Models\MyInvoisConnection;
use App\Models\Note;
use App\Models\SalesDocument;
use App\Models\User;
use App\MyInvois\CannotSendException;
use App\MyInvois\RedisUnavailableException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Sends an invoice, credit note or debit note when the user asks for it, because the app has not sent it by itself. An
 * invoice can also be sent again after it was rejected.
 */
class RequestSubmission
{
    /**
     * @throws CannotSendException
     * @throws RedisUnavailableException
     */
    public function handle(SalesDocument $document, User $user): SalesDocument
    {
        $invoice = DB::transaction(function () use ($document, $user): SalesDocument {
            $invoice = $document->lockAgain();
            if ($invoice->status === DocumentStatus::Draft) {
                throw CannotSendException::draft();
            }
            if ($invoice->status === DocumentStatus::Cancelled) {
                throw CannotSendException::cancelled($invoice->type);
            }
            if ($invoice instanceof Note) {
                $this->refuseHopelessNote($invoice);
            }
            if ($invoice->status->isWithLhdn()) {
                return $invoice;
            }
            if (! MyInvoisConnection::query()->exists()) {
                throw CannotSendException::notConnected();
            }

            // The app tries for another day.
            $invoice->forceFill(['status' => DocumentStatus::Queued, 'queued_at' => now(), 'resumed_at' => null])->save();
            $invoice->submissions()->where('status', SubmissionStatus::Pending)->update(['problem' => null]);
            AuditLog::ofDocument('send_requested', $invoice, $user);
            DB::afterCommit(fn () => $this->queue($invoice));

            return $invoice;
        });

        return $invoice->load($invoice::SHOWN_RELATIONS);
    }

    /**
     * LHDN would refuse it, or did so already. Then a new note takes its place.
     */
    private function refuseHopelessNote(Note $note): void
    {
        if ($note->status->canBeCorrected()) {
            throw CannotSendException::refusedNote($note->type);
        }
        if ($note->invoice?->status === DocumentStatus::Cancelled) {
            throw CannotSendException::invoiceCancelled($note->type, (string) $note->invoice->number);
        }
    }

    /**
     * By now the invoice is saved, so when this fails the user only has to wait or to try again.
     */
    private function queue(SalesDocument $invoice): void
    {
        try {
            SubmitInvoice::dispatch($invoice->company_id, $invoice->id);
        } catch (Throwable $exception) {
            report($exception);

            // A try that was planned before would keep the watchdog waiting for it.
            $invoice->submissions()->where('status', SubmissionStatus::Pending)->update(['retry_at' => null]);

            throw RedisUnavailableException::notSent($invoice->type);
        }
    }
}
