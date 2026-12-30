<?php

namespace App\Actions;

use App\Enums\DocumentStatus;
use App\Enums\SubmissionStatus;
use App\Jobs\SubmitInvoice;
use App\Models\AuditLog;
use App\Models\MyInvoisConnection;
use App\Models\SalesDocument;
use App\Models\User;
use App\MyInvois\CannotSendException;
use App\MyInvois\QueueUnavailableException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Sends an invoice when the user asks for it, because it was rejected or the app has not sent it by itself.
 */
class RequestSubmission
{
    /**
     * @throws CannotSendException
     * @throws QueueUnavailableException
     */
    public function handle(SalesDocument $document, User $user): SalesDocument
    {
        $invoice = DB::transaction(function () use ($document, $user): SalesDocument {
            $invoice = SalesDocument::query()->lockForUpdate()->findOrFail($document->id);
            if ($invoice->status === DocumentStatus::Draft) {
                throw CannotSendException::draft();
            }
            if ($invoice->status === DocumentStatus::Cancelled) {
                throw CannotSendException::cancelled();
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
            AuditLog::ofInvoice('send_requested', $invoice, $user);
            DB::afterCommit(fn () => $this->queue($invoice));

            return $invoice;
        });

        return $invoice->load(SalesDocument::SHOWN_RELATIONS);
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

            throw QueueUnavailableException::notSent();
        }
    }
}
