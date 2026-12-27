<?php

namespace App\Actions;

use App\Enums\DocumentStatus;
use App\Enums\SubmissionProblem;
use App\Enums\SubmissionStatus;
use App\Models\AuditLog;
use App\Models\MyInvoisConnection;
use App\Models\MyInvoisSubmission;
use App\Models\SalesDocument;
use App\MyInvois\AccessTokens;
use App\MyInvois\DocumentService;
use App\MyInvois\LoginRefusedException;
use App\MyInvois\MyInvoisUnavailableException;
use App\MyInvois\Validation;
use App\MyInvois\ValidationKind;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Asks LHDN whether a submitted invoice is valid. It only reads there, so asking twice does no harm. The invoice stays
 * submitted until LHDN gives a clear answer.
 */
class CheckValidation
{
    /**
     * How long to wait before each check. The last one repeats. LHDN asks for at least 3 to 5 seconds.
     */
    public const DELAYS = [5, 10, 30, 60, 300, 900, 1800, 3600];

    public function __construct(
        private readonly AccessTokens $accessTokens,
        private readonly DocumentService $documentService,
        private readonly FinishCancellation $finishCancellation,
    ) {}

    /**
     * For jobs. When the user asked meanwhile, a newer job goes on and this one ends.
     */
    public function handleWhenDue(string $invoiceId, int $attempt): ?int
    {
        $submission = $this->accepted($invoiceId);

        return $submission?->retry_at?->isFuture() ? null : $this->handle($invoiceId, $attempt);
    }

    /**
     * @param  int  $attempt  how often this was tried in a row, starting with 1
     * @return int|null in how many seconds to ask again, or null when there is nothing more to do
     */
    public function handle(string $invoiceId, int $attempt = 1): ?int
    {
        $invoice = SalesDocument::query()->findOrFail($invoiceId);
        $submission = $this->accepted($invoiceId);
        if ($invoice->status !== DocumentStatus::Submitted || $submission === null) {
            return null;
        }

        $connection = MyInvoisConnection::query()->first();
        if ($connection === null) {
            return $this->stop($submission, problem: null);
        }

        try {
            $token = $this->accessTokens->of($connection);
        } catch (LoginRefusedException) {
            return $this->stop($submission, SubmissionProblem::LoginRefused);
        } catch (MyInvoisUnavailableException) {
            return $this->askLater($submission, SubmissionProblem::Unavailable, $attempt);
        }

        $validation = $this->documentService->validation($token, $submission->submission_uid, (string) $submission->document_uuid);
        if ($validation->kind === ValidationKind::TokenRefused) {
            $this->accessTokens->forget($connection);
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
            $this->stop($submission, $isMistake ? SubmissionProblem::Unexpected : $submission->problem);
        }
    }

    private function accepted(string $invoiceId): ?MyInvoisSubmission
    {
        return MyInvoisSubmission::query()
            ->where('sales_document_id', $invoiceId)
            ->where('status', SubmissionStatus::Accepted)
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
            AuditLog::ofInvoice($status->value, $invoice, user: null);
        });

        return null;
    }

    /**
     * Somebody cancelled it on LHDN's website, before the app knew that it was valid.
     */
    private function finishCancelled(MyInvoisSubmission $submission, Validation $validation): null
    {
        $this->finishCancellation->handle(
            $submission->sales_document_id, $validation->cancelReason, $validation->cancelledAt ?? now(), user: null,
        );

        return null;
    }

    private function stop(MyInvoisSubmission $submission, ?SubmissionProblem $problem): null
    {
        $this->whileSubmitted($submission, fn () => $submission->forceFill(['problem' => $problem, 'retry_at' => null])->save());

        return null;
    }

    private function askLater(MyInvoisSubmission $submission, ?SubmissionProblem $problem, int $attempt, int $atLeast = 0): ?int
    {
        $delay = max(self::DELAYS[min($attempt, count(self::DELAYS)) - 1], $atLeast);
        $isWaiting = $this->whileSubmitted($submission, fn () => $submission->forceFill([
            'problem' => $problem, 'retry_at' => now()->addSeconds($delay),
        ])->save());

        return $isWaiting ? $delay : null;
    }

    /**
     * Another check may have finished while this one waited for LHDN, and its result stays.
     *
     * @param  Closure(SalesDocument): mixed  $save
     * @return bool whether the invoice was still submitted
     */
    private function whileSubmitted(MyInvoisSubmission $submission, Closure $save): bool
    {
        return DB::transaction(function () use ($submission, $save): bool {
            $invoice = SalesDocument::query()->lockForUpdate()->findOrFail($submission->sales_document_id);
            if ($invoice->status !== DocumentStatus::Submitted) {
                return false;
            }
            $save($invoice);

            return true;
        });
    }
}
