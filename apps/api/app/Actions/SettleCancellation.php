<?php

namespace App\Actions;

use App\Enums\DocumentStatus;
use App\Enums\SubmissionStatus;
use App\Models\MyInvoisConnection;
use App\Models\SalesDocument;
use App\Models\User;
use App\MyInvois\AccessTokens;
use App\MyInvois\CannotCancelException;
use App\MyInvois\DocumentService;
use App\MyInvois\LoginRefusedException;
use App\MyInvois\MyInvoisUnavailableException;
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
    ) {}

    /**
     * @param  User|null  $user  who is cancelling it now, or none when it is only checked
     * @return bool|null whether it is cancelled, or null when LHDN gave no clear answer
     *
     * @throws CannotCancelException
     * @throws RedisException while Redis is down, because it has the login token
     */
    public function handle(SalesDocument $invoice, ?User $user = null): ?bool
    {
        $submission = $invoice->submissions()->where('status', SubmissionStatus::Accepted)->firstOrFail();
        $connection = MyInvoisConnection::query()->first() ?? throw CannotCancelException::notConnected();

        try {
            $token = $this->accessTokens->of($connection);
        } catch (LoginRefusedException) {
            throw CannotCancelException::loginRefused();
        } catch (MyInvoisUnavailableException) {
            return null;
        }

        $answer = $this->documentService->validation($token, $submission->submission_uid, (string) $submission->document_uuid);
        if ($answer->kind === ValidationKind::TokenRefused) {
            $this->accessTokens->forget($connection);
        }
        if ($answer->kind === ValidationKind::Cancelled) {
            // What LHDN has counts, because of two tries the first one may have worked.
            $reason = $answer->cancelReason ?? $invoice->refresh()->cancel_reason;
            $this->finishCancellation->handle($invoice, $reason, $answer->cancelledAt ?? now(), $user);

            return true;
        }

        return $answer->kind === ValidationKind::Valid ? false : null;
    }

    /**
     * LHDN still says valid, so an old request did not work. A new one may still be on its way.
     */
    public function forgetOldRequest(string $invoiceId): void
    {
        DB::transaction(function () use ($invoiceId): void {
            $invoice = SalesDocument::ofAnyType()->lockForUpdate()->findOrFail($invoiceId);
            if ($invoice->status === DocumentStatus::Valid && $invoice->cancel_requested_at !== null && ! $invoice->isBeingCancelled()) {
                $invoice->forceFill(['cancel_requested_at' => null, 'cancel_reason' => null])->save();
            }
        });
    }
}
