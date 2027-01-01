<?php

namespace App\Actions;

use App\Enums\DocumentStatus;
use App\Enums\InvoiceAlert;
use App\Enums\SubmissionStatus;
use App\Invoicing\CancelOutcome;
use App\Models\AuditLog;
use App\Models\MyInvoisConnection;
use App\Models\SalesDocument;
use App\Models\User;
use App\MyInvois\AccessTokens;
use App\MyInvois\CannotCancelException;
use App\MyInvois\DocumentService;
use App\MyInvois\LoginRefusedException;
use App\MyInvois\MyInvoisUnavailableException;
use App\MyInvois\Validation;
use App\MyInvois\ValidationKind;
use Illuminate\Support\Facades\DB;
use RedisException;

/**
 * Finds out whether a valid invoice, credit note or debit note is cancelled at LHDN: after an unclear answer, or because somebody did it on LHDN's
 * website. It only reads there, so asking twice does no harm.
 */
class SettleCancellation
{
    public function __construct(
        private readonly AccessTokens $accessTokens,
        private readonly DocumentService $documentService,
        private readonly FinishCancellation $finishCancellation,
        private readonly NotifyIssuer $notifyIssuer,
    ) {}

    /**
     * @param  User|null  $user  who is cancelling it now, or none when it is only checked
     * @return bool|null whether it is cancelled, or null when LHDN gave no clear answer
     *
     * @throws CannotCancelException
     * @throws RedisException while Redis is down, because it has the login token
     */
    public function handle(SalesDocument $invoice, ?User $user = null, ?User $viewer = null): ?bool
    {
        return match ($this->ask($invoice, $user, $viewer)->kind) {
            ValidationKind::Cancelled => true,
            ValidationKind::Valid => false,
            default => null,
        };
    }

    /**
     * The same, with the whole answer: LHDN may say how long to wait. When it is cancelled there, it is cancelled here too.
     *
     * @param  User|null  $user  who asked to cancel it just now
     * @param  User|null  $viewer  who only asked what came of it, and sees the answer on the page
     *
     * @throws CannotCancelException
     * @throws RedisException
     */
    public function ask(SalesDocument $invoice, ?User $user = null, ?User $viewer = null): Validation
    {
        $submission = $invoice->submissions()->where('status', SubmissionStatus::Accepted)->firstOrFail();
        $connection = MyInvoisConnection::query()->first() ?? throw CannotCancelException::notConnected();

        try {
            $token = $this->accessTokens->of($connection);
        } catch (LoginRefusedException) {
            throw CannotCancelException::loginRefused();
        } catch (MyInvoisUnavailableException $exception) {
            return new Validation(ValidationKind::Unknown, retryAfter: $exception->busyFor ?? 0, isBusy: $exception->busyFor !== null);
        }

        $answer = $this->documentService->validation($token, $submission->submission_uid, (string) $submission->document_uuid);
        if ($answer->kind === ValidationKind::TokenRefused) {
            $this->accessTokens->forget($connection);
        }
        if ($answer->kind === ValidationKind::Cancelled) {
            // What LHDN has counts, because of two tries the first one may have worked.
            $reason = $answer->cancelReason ?? $invoice->refresh()->cancel_reason;
            $this->finishCancellation->handle($invoice, $reason, $answer->cancelledAt ?? now(), $user, $viewer);
        }

        return $answer;
    }

    /**
     * LHDN still says valid, so an old request did not work. A new one may still be on its way.
     */
    public function forgetOldRequest(string $invoiceId, ?User $viewer = null): void
    {
        DB::transaction(function () use ($invoiceId, $viewer): void {
            $invoice = SalesDocument::ofAnyType()->lockForUpdate()->findOrFail($invoiceId);
            if ($invoice->status === DocumentStatus::Valid && $invoice->cancel_requested_at !== null && ! $invoice->isBeingCancelled()) {
                // Before the request is gone, because the email goes to whoever made it.
                $this->notifyIssuer->aboutCancellation($invoice, InvoiceAlert::NotCancelled, $viewer);
                $invoice->forceFill(['cancel_requested_at' => null, 'cancel_reason' => null])->save();
                $invoice->submissions()->update(['retry_at' => null]);
                AuditLog::ofDocument(CancelOutcome::NOT_CANCELLED, $invoice, user: null);
            }
        });
    }
}
