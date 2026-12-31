<?php

namespace App\Actions;

use App\Enums\DocumentStatus;
use App\Enums\InvoiceAlert;
use App\Enums\SubmissionProblem;
use App\Enums\SubmissionStatus;
use App\Models\AuditLog;
use App\Models\MyInvoisConnection;
use App\Models\MyInvoisSubmission;
use App\Models\SalesDocument;
use App\MyInvois\AccessTokens;
use App\MyInvois\BusyWaits;
use App\MyInvois\DocumentService;
use App\MyInvois\LoginRefusedException;
use App\MyInvois\MyInvoisUnavailableException;
use App\MyInvois\Validation;
use App\MyInvois\ValidationKind;
use App\MyInvois\WaitingInvoices;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Asks LHDN whether a submitted invoice, credit note or debit note is valid. All of them are called invoice here. It only
 * reads there, so asking twice does no harm. The invoice stays
 * submitted until LHDN gives a clear answer.
 */
class CheckValidation
{
    // MySQL cancels one of two transactions that wait for each other, and trying again is then enough.
    private const ATTEMPTS = 3;

    /**
     * How long to wait before each check. The last one repeats. LHDN asks for at least 3 to 5 seconds. Too many requests do
     * not count as a check.
     */
    public const DELAYS = [5, 10, 30, 60, 300, 900, 1800, 3600];

    public function __construct(
        private readonly AccessTokens $accessTokens,
        private readonly DocumentService $documentService,
        private readonly FinishCancellation $finishCancellation,
        private readonly NotifyIssuer $notifyIssuer,
    ) {}

    /**
     * For jobs. When the user asked meanwhile, a newer job goes on and this one ends.
     */
    public function handleWhenDue(string $invoiceId, int $attempt, ?int $deadline = null): ?int
    {
        $submission = $this->accepted($invoiceId);

        return $submission?->retry_at?->isFuture() ? null : $this->handle($invoiceId, $attempt, $deadline);
    }

    /**
     * @param  int  $attempt  how often this was tried in a row, starting with 1
     * @param  int|null  $deadline  the timestamp after which the job ends, if it has one
     * @return int|null in how many seconds to ask again, or null when there is nothing more to do
     */
    public function handle(string $invoiceId, int $attempt = 1, ?int $deadline = null): ?int
    {
        $invoice = SalesDocument::ofAnyType()->findOrFail($invoiceId);
        $submission = $this->accepted($invoiceId);
        if ($invoice->status !== DocumentStatus::Submitted || $submission === null) {
            return null;
        }

        $connection = MyInvoisConnection::query()->first();
        if ($connection === null) {
            return $this->stop($submission, problem: null);
        }
        if ($attempt === 1) {
            BusyWaits::whileChecking($invoiceId)->forget();
        }

        try {
            $token = $this->accessTokens->of($connection);
        } catch (LoginRefusedException) {
            return $this->stop($submission, SubmissionProblem::LoginRefused, InvoiceAlert::LoginRefused);
        } catch (MyInvoisUnavailableException $exception) {
            return $exception->busyFor === null
                ? $this->askLater($submission, SubmissionProblem::Unavailable, $attempt)
                : $this->waitWhileBusy($submission, SubmissionProblem::Unavailable, $exception->busyFor, $deadline);
        }

        $validation = $this->documentService->validation($token, $submission->submission_uid, (string) $submission->document_uuid);
        if ($validation->kind === ValidationKind::TokenRefused) {
            $this->accessTokens->forget($connection);
        }
        if ($validation->isBusy) {
            $problem = $validation->kind === ValidationKind::InvalidWithoutReasons ? SubmissionProblem::ReasonsMissing : SubmissionProblem::Unavailable;

            return $this->waitWhileBusy($submission, $problem, $validation->retryAfter, $deadline);
        }

        return match ($validation->kind) {
            ValidationKind::Valid => $this->decide($submission, DocumentStatus::Valid, $validation),
            ValidationKind::Invalid => $this->decide($submission, DocumentStatus::Invalid, $validation),
            ValidationKind::Cancelled => $this->finishCancelled($submission, $validation),
            ValidationKind::InProgress => $this->askLater($submission, null, $attempt),
            ValidationKind::InvalidWithoutReasons => $this->askLater($submission, SubmissionProblem::ReasonsMissing, $attempt, $validation->retryAfter),
            ValidationKind::TokenRefused, ValidationKind::Unknown => $this->askLater($submission, SubmissionProblem::Unavailable, $attempt, $validation->retryAfter),
        };
    }

    /**
     * After the last check, so that the page no longer promises another one.
     *
     * @param  bool  $isMistake  whether it ended because of a mistake in the app, and not because the time was up
     */
    public function giveUp(string $invoiceId, bool $isMistake): void
    {
        $submission = $this->accepted($invoiceId);
        // A newer job may still go on.
        if ($submission !== null && ! $submission->retry_at?->isFuture()) {
            $isMistake
                ? $this->stop($submission, SubmissionProblem::Unexpected, InvoiceAlert::Unexpected)
                : $this->stop($submission, $submission->problem, InvoiceAlert::TimedOut);
        }
    }

    /**
     * When Redis is down, so that LHDN could not be asked or the next check could not be queued.
     *
     * @return bool|null whether the watchdog will ask in time, or null when another worker has settled it meanwhile. If it
     *                   will not, the page no longer promises another check.
     */
    public function leaveToWatchdog(string $invoiceId): ?bool
    {
        $submission = $this->accepted($invoiceId);
        if ($submission === null) {
            return null;
        }

        $goesOn = false;
        $isWaiting = $this->whileSubmitted($submission, function (SalesDocument $invoice) use ($submission, &$goesOn): void {
            $planned = $submission->retry_at?->isFuture() ? $submission->retry_at : now();
            $goesOn = ! WaitingInvoices::isForTheUser($submission->problem)
                && WaitingInvoices::deadline($invoice)?->isAfter($planned->copy()->addMinutes(WaitingInvoices::MINUTES_UNTIL_RESUMED)) === true;
            $submission->forceFill(['retry_at' => $goesOn ? $planned : null])->save();
            if ($goesOn) {
                // It would otherwise leave an invoice alone that it started within the last hour. For the user nothing has changed.
                $invoice->timestamps = false;
                $invoice->forceFill(['resumed_at' => null])->save();
            }
        });

        return $isWaiting ? $goesOn : null;
    }

    /**
     * The newest one, because LHDN also keeps the document from before a correction.
     */
    private function accepted(string $invoiceId): ?MyInvoisSubmission
    {
        return MyInvoisSubmission::query()
            ->where('sales_document_id', $invoiceId)
            ->where('status', SubmissionStatus::Accepted)
            ->orderByDesc('id')
            ->first();
    }

    private function decide(MyInvoisSubmission $submission, DocumentStatus $status, Validation $validation): null
    {
        $this->whileSubmitted($submission, function (SalesDocument $invoice) use ($submission, $status, $validation): void {
            $submission->forceFill([
                'validated_at' => $validation->validatedAt,
                'long_id' => $validation->longId,
                'errors' => $validation->errors === [] ? null : $validation->errors,
                'problem' => null,
                'retry_at' => null,
            ])->save();
            $invoice->forceFill(['status' => $status])->save();
            AuditLog::ofDocument($status->value, $invoice, user: null);
            if ($status === DocumentStatus::Invalid) {
                $this->notifyIssuer->handle($invoice->id, InvoiceAlert::Invalid);
            }
        });

        return null;
    }

    /**
     * Somebody cancelled it on LHDN's website, before the app knew that it was valid.
     */
    private function finishCancelled(MyInvoisSubmission $submission, Validation $validation): null
    {
        $invoice = SalesDocument::ofAnyType()->findOrFail($submission->sales_document_id);
        DB::transaction(function () use ($invoice, $submission, $validation): void {
            $locked = $invoice->lockAgain();
            if ($this->isCurrent($submission)) {
                $this->finishCancellation->handle($locked, $validation->cancelReason, $validation->cancelledAt ?? now(), user: null);
            }
        }, self::ATTEMPTS);

        return null;
    }

    /**
     * @param  InvoiceAlert|null  $alert  what to tell the user, or null when they stopped it themselves
     */
    private function stop(MyInvoisSubmission $submission, ?SubmissionProblem $problem, ?InvoiceAlert $alert = null): null
    {
        $this->whileSubmitted($submission, function (SalesDocument $invoice) use ($submission, $problem, $alert): void {
            $submission->forceFill(['problem' => $problem, 'retry_at' => null])->save();
            if ($alert !== null && ($alert !== InvoiceAlert::TimedOut || WaitingInvoices::hasEnded($invoice))) {
                $this->notifyIssuer->handle($invoice->id, $alert);
            }
        });

        return null;
    }

    private function askLater(MyInvoisSubmission $submission, ?SubmissionProblem $problem, int $attempt, int $atLeast = 0): ?int
    {
        $tries = BusyWaits::whileChecking($submission->sales_document_id)->triesIn($attempt);

        return $this->askIn(max(self::DELAYS[min($tries, count(self::DELAYS)) - 1], $atLeast), $submission, $problem);
    }

    private function waitWhileBusy(MyInvoisSubmission $submission, SubmissionProblem $problem, int $seconds, ?int $deadline): ?int
    {
        return $this->askIn(BusyWaits::whileChecking($submission->sales_document_id)->add($seconds, $deadline), $submission, $problem);
    }

    private function askIn(int $delay, MyInvoisSubmission $submission, ?SubmissionProblem $problem): ?int
    {
        $isWaiting = $this->whileSubmitted($submission, fn () => $submission->forceFill([
            'problem' => $problem, 'retry_at' => now()->addSeconds($delay),
        ])->save());

        return $isWaiting ? $delay : null;
    }

    /**
     * Another check may have finished while this one waited for LHDN, and its result stays. The invoice may even be
     * corrected and submitted again since.
     *
     * @param  Closure(SalesDocument): mixed  $save
     * @return bool whether the invoice was still submitted, with this document
     */
    private function whileSubmitted(MyInvoisSubmission $submission, Closure $save): bool
    {
        return DB::transaction(function () use ($submission, $save): bool {
            $invoice = SalesDocument::ofAnyType()->lockForUpdate()->findOrFail($submission->sales_document_id);
            if ($invoice->status !== DocumentStatus::Submitted || ! $this->isCurrent($submission)) {
                return false;
            }
            $save($invoice);

            return true;
        });
    }

    /**
     * Call it while the invoice is locked, or it could be corrected right after.
     */
    private function isCurrent(MyInvoisSubmission $submission): bool
    {
        return $this->accepted($submission->sales_document_id)?->is($submission) === true;
    }
}
