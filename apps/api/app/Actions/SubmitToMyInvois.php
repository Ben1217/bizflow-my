<?php

namespace App\Actions;

use App\Enums\DocumentStatus;
use App\Enums\InvoiceAlert;
use App\Enums\SubmissionProblem;
use App\Enums\SubmissionStatus;
use App\Jobs\FetchValidationResult;
use App\Models\AuditLog;
use App\Models\MyInvoisConnection;
use App\Models\MyInvoisSubmission;
use App\Models\SalesDocument;
use App\MyInvois\AccessTokens;
use App\MyInvois\Answer;
use App\MyInvois\AnswerKind;
use App\MyInvois\BusyWaits;
use App\MyInvois\DocumentService;
use App\MyInvois\InvoiceDocument;
use App\MyInvois\LoginRefusedException;
use App\MyInvois\MyInvoisUnavailableException;
use App\MyInvois\WaitingInvoices;
use Illuminate\Support\Facades\DB;

/**
 * Gets an issued invoice, credit note or debit note to LHDN, and never twice. All of them are called invoice here, because
 * they differ only in the document that InvoiceDocument writes. When an answer is lost, it first finds out whether LHDN has the
 * invoice, because LHDN itself notices a second copy only for two hours. While that is unclear the invoice requires
 * reconciliation: the app goes on searching, but only the user can have it sent again, which makes it queued.
 */
class SubmitToMyInvois
{
    /**
     * How long to wait after each failure. The last one repeats. Too many requests are not a failure.
     */
    public const RETRY_DELAYS = [60, 300, 900, 1800, 3600];

    // Longer than a job may run (Horizon's timeout is 60), and shorter than the queue waits for it (retry_after is 90).
    private const LOCK_SECONDS = 80;

    // A search looks one second to either side, so it can then tell two documents of an invoice apart.
    private const SECONDS_BETWEEN_DOCUMENTS = 2;

    // LHDN compares a document with those of the last two hours.
    private const HOURS_RECOGNISED = 2;

    public function __construct(
        private readonly AccessTokens $accessTokens,
        private readonly DocumentService $documentService,
        private readonly InvoiceDocument $invoiceDocument,
        private readonly NotifyIssuer $notifyIssuer,
    ) {}

    /**
     * @param  int  $attempt  how often this job ran, starting with 1
     * @param  int|null  $deadline  the timestamp after which the job ends, if it has one
     * @return int|null in how many seconds to try again, or null when there is nothing more to do
     */
    public function handle(string $invoiceId, int $attempt, ?int $deadline = null): ?int
    {
        $connection = MyInvoisConnection::query()->first();
        if ($connection === null) {
            // Nothing tries again until the user connects the company and sends the invoice, so promise nothing.
            MyInvoisSubmission::query()
                ->where('sales_document_id', $invoiceId)
                ->where('status', SubmissionStatus::Pending)
                ->update(['problem' => null, 'retry_at' => null]);

            return null;
        }

        $submission = $this->claim($invoiceId, isRetry: $attempt > 1);
        if (! $submission instanceof MyInvoisSubmission) {
            return $submission;
        }
        if ($attempt === 1) {
            // A new job, so the waits of an earlier one no longer matter.
            BusyWaits::whileSending($invoiceId)->forget();
        }

        $isReconciling = $submission->sent_at !== null;
        try {
            $token = $this->accessTokens->of($connection);
        } catch (LoginRefusedException) {
            $this->requireReconciliationIf($isReconciling, $invoiceId);
            $this->release($submission, SubmissionProblem::LoginRefused);
            $this->notifyIssuer->handle($invoiceId, InvoiceAlert::LoginRefused);

            return null;
        } catch (MyInvoisUnavailableException $exception) {
            $this->requireReconciliationIf($isReconciling, $invoiceId);

            return $exception->busyFor === null
                ? $this->tryLater($submission, $attempt)
                : $this->waitWhileBusy($submission, $exception->busyFor, $deadline);
        }

        $invoice = SalesDocument::ofAnyType()->with('lines')->findOrFail($invoiceId);
        $answer = $isReconciling
            ? $this->documentService->find($token, $invoice->type, (string) $invoice->number, $submission->issued_at, $this->acceptedUuids($invoice))
            : $this->send($submission, $invoice, $token);
        $isUnclear = in_array($answer->kind, [AnswerKind::Unknown, AnswerKind::TokenRefused], true);
        $this->requireReconciliationIf($isReconciling && $isUnclear, $invoiceId);

        if ($answer->kind === AnswerKind::NotFound) {
            if ($invoice->status === DocumentStatus::ReconciliationRequired) {
                $this->release($submission, SubmissionProblem::NotFound);

                return null;
            }
            $submission = $this->renewIfForgotten($submission);
            $answer = $this->send($submission, $invoice, $token);
        }
        if ($answer->kind === AnswerKind::TokenRefused) {
            $this->accessTokens->forget($connection);
        }

        return $this->finish($submission, $answer, $attempt, $deadline);
    }

    /**
     * After the last try, so that the page no longer promises another one.
     */
    public function giveUp(string $invoiceId, SubmissionProblem $problem): void
    {
        DB::transaction(function () use ($invoiceId, $problem): void {
            $invoice = SalesDocument::ofAnyType()->lockForUpdate()->findOrFail($invoiceId);
            $submission = $this->pending($invoice);
            if ($submission === null) {
                // The job never got to work, for example because no worker ran.
                $isUnexpected = false;
            } elseif (! $submission->retry_at?->isFuture()) {
                // The lock stays until it ends, because a newer job may be busy right now.
                $submission->forceFill(['problem' => $problem, 'retry_at' => null])->save();
                $this->requireReconciliationIf($submission->sent_at !== null, $invoiceId);
                $isUnexpected = $problem === SubmissionProblem::Unexpected;
            } else {
                // A newer job still goes on.
                return;
            }

            $this->notifyThatItStopped($invoice, $isUnexpected);
        });
    }

    /**
     * Not when the user had it sent again meanwhile, which starts a new day.
     */
    private function notifyThatItStopped(SalesDocument $invoice, bool $isUnexpected): void
    {
        if ($isUnexpected) {
            $this->notifyIssuer->handle($invoice->id, InvoiceAlert::Unexpected);
        } elseif ($invoice->status->isWaitingToBeSent() && WaitingInvoices::hasEnded($invoice)) {
            $this->notifyIssuer->handle($invoice->id, InvoiceAlert::TimedOut);
        }
    }

    /**
     * Makes sure that only one worker at a time is busy with an invoice.
     *
     * @return MyInvoisSubmission|int|null the seconds to wait when another worker has it, or null when nothing is to do
     */
    private function claim(string $invoiceId, bool $isRetry): MyInvoisSubmission|int|null
    {
        return DB::transaction(function () use ($invoiceId, $isRetry): MyInvoisSubmission|int|null {
            // Locks the invoice, because there may be no submission to lock yet.
            $invoice = SalesDocument::ofAnyType()->lockForUpdate()->findOrFail($invoiceId);
            if (! $invoice->status->isWaitingToBeSent()) {
                return null;
            }

            $submission = $this->pending($invoice) ?? (new MyInvoisSubmission)->forceFill([
                'sales_document_id' => $invoice->id, 'status' => SubmissionStatus::Pending,
            ]);
            if ($submission->locked_until?->isFuture()) {
                return (int) ceil(now()->diffInSeconds($submission->locked_until));
            }
            if ($isRetry && $submission->retry_at?->isFuture()) {
                // The user asked again meanwhile, and that job goes on.
                return null;
            }
            $secondsToWait = $submission->sent_at === null ? $this->secondsAfterLastDocument($invoice) : 0;
            if ($secondsToWait > 0) {
                return $secondsToWait;
            }

            $submission->forceFill([
                // Only a document that LHDN may have must keep its moment.
                'issued_at' => $submission->sent_at === null ? now() : $submission->issued_at,
                'locked_until' => now()->addSeconds(self::LOCK_SECONDS),
                'retry_at' => null,
            ])->save();

            return $submission;
        });
    }

    private function requireReconciliationIf(bool $isRequired, string $invoiceId): void
    {
        if (! $isRequired) {
            return;
        }

        DB::transaction(function () use ($invoiceId): void {
            $invoice = SalesDocument::ofAnyType()->lockForUpdate()->findOrFail($invoiceId);
            if ($invoice->status === DocumentStatus::Queued) {
                $invoice->forceFill(['status' => DocumentStatus::ReconciliationRequired])->save();
                AuditLog::ofDocument(DocumentStatus::ReconciliationRequired->value, $invoice, user: null);
                $this->notifyIssuer->handle($invoice->id, InvoiceAlert::Reconciliation);
            }
        });
    }

    private function pending(SalesDocument $invoice): ?MyInvoisSubmission
    {
        return $invoice->submissions()->where('status', SubmissionStatus::Pending)->first();
    }

    /**
     * LHDN keeps the invalid documents from before a correction, with the same number.
     *
     * @return list<string>
     */
    private function acceptedUuids(SalesDocument $invoice): array
    {
        return array_values($invoice->submissions()->whereNotNull('document_uuid')->pluck('document_uuid')->all());
    }

    /**
     * How long to wait before a new document may get its moment of issue.
     */
    private function secondsAfterLastDocument(SalesDocument $invoice): int
    {
        $last = $invoice->submissions()->where('status', SubmissionStatus::Accepted)->first();
        $earliest = $last?->issued_at->copy()->addSeconds(self::SECONDS_BETWEEN_DOCUMENTS);

        return $earliest?->isFuture() === true ? (int) ceil(now()->diffInSeconds($earliest)) : 0;
    }

    private function send(MyInvoisSubmission $submission, SalesDocument $invoice, string $token): Answer
    {
        $document = $this->invoiceDocument->toJson($invoice, $submission->issued_at);
        if (InvoiceDocument::isTooLarge($document)) {
            // Issued before IssueInvoice checked the size.
            return Answer::tooLarge($invoice->type);
        }

        $sentBefore = $submission->sent_at;
        // Saved before it is sent, so that a worker that dies here leaves a trace.
        DB::transaction(function () use ($submission, $invoice, $document): void {
            $submission->forceFill(['sent_at' => now(), 'document_hash' => hash('sha256', $document)])->save();
            AuditLog::ofDocument('sent', $invoice, user: null);
        });

        $answer = $this->documentService->submit($token, $document, (string) $invoice->number);
        if (in_array($answer->kind, [AnswerKind::NotTaken, AnswerKind::TokenRefused], true)) {
            // This time does not count. LHDN may still have it from an earlier one.
            $submission->sent_at = $sentBefore;
        }

        return $answer;
    }

    /**
     * LHDN no longer recognises the old moment, which then has no use and only makes the document look old.
     */
    private function renewIfForgotten(MyInvoisSubmission $submission): MyInvoisSubmission
    {
        if ($submission->issued_at->isAfter(now()->subHours(self::HOURS_RECOGNISED))) {
            return $submission;
        }

        return DB::transaction(function () use ($submission): MyInvoisSubmission {
            $next = (new MyInvoisSubmission)->forceFill([
                'sales_document_id' => $submission->sales_document_id,
                'status' => SubmissionStatus::Pending,
                'issued_at' => now(),
                'locked_until' => $submission->locked_until,
            ]);
            $submission->forceFill(['status' => SubmissionStatus::Lost, 'locked_until' => null, 'problem' => null])->save();
            $next->save();

            return $next;
        });
    }

    private function finish(MyInvoisSubmission $submission, Answer $answer, int $attempt, ?int $deadline): ?int
    {
        if ($answer->kind === AnswerKind::Accepted) {
            $this->close($submission, SubmissionStatus::Accepted, DocumentStatus::Submitted, $answer);

            return null;
        }
        if ($answer->kind === AnswerKind::Rejected) {
            $this->close($submission, SubmissionStatus::Rejected, DocumentStatus::Rejected, $answer);

            return null;
        }

        return $answer->isBusy
            ? $this->waitWhileBusy($submission, $answer->retryAfter, $deadline)
            : $this->tryLater($submission, $attempt, $answer->retryAfter);
    }

    /**
     * It is no failure when LHDN gets too many requests, so it must not make the delays of later failures longer.
     */
    private function waitWhileBusy(MyInvoisSubmission $submission, int $seconds, ?int $deadline): int
    {
        $delay = BusyWaits::whileSending($submission->sales_document_id)->add($seconds, $deadline);
        $this->release($submission, SubmissionProblem::Unavailable, $delay);

        return $delay;
    }

    private function close(MyInvoisSubmission $submission, SubmissionStatus $status, DocumentStatus $invoiceStatus, Answer $answer): void
    {
        $checkIn = $status === SubmissionStatus::Accepted ? CheckValidation::DELAYS[0] : null;

        DB::transaction(function () use ($submission, $status, $invoiceStatus, $answer, $checkIn): void {
            $invoice = SalesDocument::ofAnyType()->lockForUpdate()->findOrFail($submission->sales_document_id);
            $submission->forceFill([
                'status' => $status,
                'submission_uid' => $answer->submissionUid,
                'document_uuid' => $answer->documentUuid,
                'errors' => $answer->errors === [] ? null : $answer->errors,
                'answered_at' => now(),
                'retry_at' => $checkIn === null ? null : now()->addSeconds($checkIn),
                'locked_until' => null,
                'problem' => null,
            ])->save();
            $invoice->forceFill(['status' => $invoiceStatus])->save();
            AuditLog::ofDocument($invoiceStatus->value, $invoice, user: null);
            if ($invoiceStatus === DocumentStatus::Rejected) {
                $this->notifyIssuer->handle($invoice->id, InvoiceAlert::Rejected);
            }
            if ($checkIn !== null) {
                FetchValidationResult::dispatch($invoice->company_id, $invoice->id)->delay($checkIn)->afterCommit();
            }
        });
    }

    private function tryLater(MyInvoisSubmission $submission, int $attempt, int $atLeast = 0): int
    {
        $failures = BusyWaits::whileSending($submission->sales_document_id)->triesIn($attempt);
        $delay = max(self::RETRY_DELAYS[min($failures, count(self::RETRY_DELAYS)) - 1], $atLeast);
        $this->release($submission, SubmissionProblem::Unavailable, $delay);

        return $delay;
    }

    private function release(MyInvoisSubmission $submission, SubmissionProblem $problem, ?int $retryIn = null): void
    {
        $submission->forceFill([
            'problem' => $problem,
            'retry_at' => $retryIn === null ? null : now()->addSeconds($retryIn),
            'locked_until' => null,
        ])->save();
    }
}
