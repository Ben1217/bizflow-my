<?php

namespace App\Actions;

use App\Enums\DocumentStatus;
use App\Enums\SubmissionStatus;
use App\Models\AuditLog;
use App\Models\MyInvoisConnection;
use App\Models\SalesDocument;
use App\Models\User;
use App\MyInvois\AccessTokens;
use App\MyInvois\Cancellation;
use App\MyInvois\CancellationKind;
use App\MyInvois\CannotCancelException;
use App\MyInvois\DocumentService;
use App\MyInvois\LoginRefusedException;
use App\MyInvois\MyInvoisUnavailableException;
use Illuminate\Support\Facades\DB;

/**
 * Cancels an invoice for the user, at LHDN too when it is valid there. The request is saved before LHDN is asked, so that
 * a lost answer or a crash leaves a trace that the next try or SettleCancellation clears up.
 */
class CancelInvoice
{
    // MySQL cancels one of two transactions that wait for each other, and trying again is then enough.
    private const ATTEMPTS = 3;

    private const REQUEST = ['cancel_requested_at', 'cancel_reason'];

    private const NO_REQUEST = ['cancel_requested_at' => null, 'cancel_reason' => null];

    public function __construct(
        private readonly AccessTokens $accessTokens,
        private readonly DocumentService $documentService,
        private readonly FinishCancellation $finishCancellation,
        private readonly SettleCancellation $settleCancellation,
    ) {}

    /**
     * @throws CannotCancelException
     */
    public function handle(SalesDocument $document, string $reason, User $user): SalesDocument
    {
        $earlier = DB::transaction(fn (): ?array => $this->start($document->id, $reason, $user), self::ATTEMPTS);
        $invoice = $document->refresh();
        if ($earlier !== null) {
            $this->cancelAtLhdn($invoice, $reason, $earlier, $user);
        }

        return $invoice->refresh()->load(SalesDocument::SHOWN_RELATIONS);
    }

    /**
     * @return array<string, mixed>|null the request before this one, or null when LHDN need not be asked
     */
    private function start(string $invoiceId, string $reason, User $user): ?array
    {
        $invoice = SalesDocument::query()->lockForUpdate()->findOrFail($invoiceId);
        if ($invoice->status === DocumentStatus::Cancelled) {
            // Asking twice is not a mistake.
            return null;
        }
        $this->refuseUnlessPossible($invoice);

        if ($invoice->status !== DocumentStatus::Valid) {
            // LHDN has no valid document that it could cancel.
            $this->finishCancellation->handle($invoice->id, $reason, now(), $user);

            return null;
        }
        $this->refuseUnlessPossibleAtLhdn($invoice);

        $earlier = $invoice->only(self::REQUEST);
        $invoice->forceFill(['cancel_requested_at' => now(), 'cancel_reason' => $reason])->save();
        AuditLog::ofInvoice('cancel_requested', $invoice, $user);

        return $earlier;
    }

    private function refuseUnlessPossible(SalesDocument $invoice): void
    {
        if ($invoice->status === DocumentStatus::Draft) {
            throw CannotCancelException::draft();
        }
        if (! $invoice->status->canBeCancelled()) {
            throw CannotCancelException::withLhdn();
        }
        if ($invoice->payments()->whereNull('voided_at')->exists()) {
            throw CannotCancelException::hasPayments();
        }
        $notes = $invoice->activeCreditNotes();
        if ($notes->isNotEmpty()) {
            throw CannotCancelException::hasCreditNotes($notes->pluck('number')->all());
        }
    }

    private function refuseUnlessPossibleAtLhdn(SalesDocument $invoice): void
    {
        if ($invoice->isBeingCancelled()) {
            throw CannotCancelException::inProgress();
        }
        if ($invoice->isTooLateToCancel()) {
            throw CannotCancelException::tooLate();
        }
        if (! MyInvoisConnection::query()->exists()) {
            throw CannotCancelException::notConnected();
        }
    }

    /**
     * @param  array<string, mixed>  $earlier
     */
    private function cancelAtLhdn(SalesDocument $invoice, string $reason, array $earlier, User $user): void
    {
        try {
            $answer = $this->ask($invoice, $reason);
        } catch (CannotCancelException $exception) {
            // LHDN never got this request, but an earlier one may still be unclear.
            $this->replaceRequest($invoice, $earlier);

            throw $exception;
        }

        match ($answer->kind) {
            CancellationKind::Cancelled => $this->finishCancellation->handle($invoice->id, $reason, now(), $user),
            CancellationKind::Unclear => $this->settle($invoice, $user) ?: throw CannotCancelException::unclear(),
            CancellationKind::NotTaken, CancellationKind::TokenRefused => $this->giveUp($invoice, $answer, $earlier),
            default => $this->acceptRefusal($invoice, $answer, $earlier, $user),
        };
    }

    /**
     * @throws CannotCancelException when LHDN was not asked
     */
    private function ask(SalesDocument $invoice, string $reason): Cancellation
    {
        $answer = $this->askOnce($invoice, $reason);

        // LHDN can end a token early, and a new one is then enough.
        return $answer->kind === CancellationKind::TokenRefused ? $this->askOnce($invoice, $reason) : $answer;
    }

    private function askOnce(SalesDocument $invoice, string $reason): Cancellation
    {
        $connection = MyInvoisConnection::query()->first() ?? throw CannotCancelException::notConnected();
        $submission = $invoice->submissions()->where('status', SubmissionStatus::Accepted)->firstOrFail();

        try {
            $token = $this->accessTokens->of($connection);
        } catch (LoginRefusedException) {
            throw CannotCancelException::loginRefused();
        } catch (MyInvoisUnavailableException) {
            throw CannotCancelException::unavailable();
        }

        $answer = $this->documentService->cancel($token, (string) $submission->document_uuid, $reason);
        if ($answer->kind === CancellationKind::TokenRefused) {
            $this->accessTokens->forget($connection);
        }

        return $answer;
    }

    /**
     * @return bool|null whether it is cancelled, or null when that is still unclear
     */
    private function settle(SalesDocument $invoice, User $user): ?bool
    {
        try {
            return $this->settleCancellation->handle($invoice, $user);
        } catch (CannotCancelException) {
            // Why LHDN could not be asked matters less than that the invoice may be cancelled there.
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $earlier
     */
    private function giveUp(SalesDocument $invoice, Cancellation $answer, array $earlier): never
    {
        $this->replaceRequest($invoice, $earlier);

        throw $answer->kind === CancellationKind::NotTaken
            ? CannotCancelException::tooMany($answer->retryAfter)
            : CannotCancelException::unavailable();
    }

    /**
     * @param  array<string, mixed>  $earlier
     */
    private function acceptRefusal(SalesDocument $invoice, Cancellation $answer, array $earlier, User $user): void
    {
        // LHDN may refuse this request because an earlier one worked.
        $isCancelled = $earlier['cancel_requested_at'] === null ? false : $this->settle($invoice, $user);
        if ($isCancelled === true) {
            return;
        }
        $this->replaceRequest($invoice, $isCancelled === null ? $earlier : self::NO_REQUEST);

        throw match ($answer->kind) {
            CancellationKind::TooLate => CannotCancelException::tooLate(),
            CancellationKind::Referenced => CannotCancelException::referenced(),
            default => CannotCancelException::refused($answer->message),
        };
    }

    /**
     * @param  array<string, mixed>  $request
     */
    private function replaceRequest(SalesDocument $invoice, array $request): void
    {
        DB::transaction(function () use ($invoice, $request): void {
            $current = SalesDocument::query()->lockForUpdate()->findOrFail($invoice->id);
            // A check may have found out meanwhile that it is cancelled.
            if ($current->status === DocumentStatus::Valid) {
                $current->forceFill($request)->save();
            }
        });
    }
}
