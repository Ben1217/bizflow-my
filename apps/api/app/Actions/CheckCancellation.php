<?php

namespace App\Actions;

use App\Enums\InvoiceAlert;
use App\Enums\SubmissionStatus;
use App\Models\AuditLog;
use App\Models\SalesDocument;
use App\MyInvois\CannotCancelException;
use App\MyInvois\UnclearCancellations;
use App\MyInvois\Validation;
use App\MyInvois\ValidationKind;
use Illuminate\Support\Facades\DB;
use RedisException;

/**
 * Finds out by itself what came of an unclear cancellation. It only reads at LHDN, and never asks to cancel again.
 */
class CheckCancellation
{
    public function __construct(
        private readonly SettleCancellation $settleCancellation,
        private readonly NotifyIssuer $notifyIssuer,
    ) {}

    /**
     * @return bool whether LHDN can be asked about the next document now
     */
    public function handle(string $documentId): bool
    {
        $document = $this->claim($documentId);
        if ($document === null) {
            return true;
        }

        $answer = $this->ask($document);
        if ($answer?->kind === ValidationKind::Cancelled) {
            return true;
        }
        if ($answer?->kind === ValidationKind::Valid) {
            $this->settleCancellation->forgetOldRequest($documentId);

            return true;
        }

        $this->wait($documentId, $answer->retryAfter ?? 0);
        $this->stopWhenOver($documentId);

        return ! in_array($answer?->kind, [null, ValidationKind::Unknown, ValidationKind::TokenRefused], true);
    }

    /**
     * Tells the user before the time to cancel runs out. Doing it often sends one email.
     */
    public function warn(string $documentId): void
    {
        $document = SalesDocument::ofAnyType()->tap(UnclearCancellations::waiting(...))->find($documentId);
        if ($document !== null && UnclearCancellations::needsWarning($document)) {
            $this->notifyIssuer->aboutCancellation($document, InvoiceAlert::CancellationUnclear);
        }
    }

    /**
     * Plans the next check before this one, so that a second run does not ask too, and a crash does not repeat every minute.
     */
    private function claim(string $documentId): ?SalesDocument
    {
        return DB::transaction(function () use ($documentId): ?SalesDocument {
            $document = SalesDocument::ofAnyType()->tap(UnclearCancellations::due(...))->lockForUpdate()->find($documentId);
            if ($document !== null) {
                $nextCheck = now()->addSeconds(UnclearCancellations::secondsToWait($document));
                $document->validSubmission()?->forceFill(['retry_at' => $nextCheck])->save();
            }

            return $document;
        });
    }

    /**
     * @return Validation|null null when LHDN could not be asked
     */
    private function ask(SalesDocument $document): ?Validation
    {
        try {
            return $this->settleCancellation->ask($document);
        } catch (CannotCancelException) {
            // The company is not connected, or its login is refused. The user sees that on the page of the connection.
            return null;
        } catch (RedisException $exception) {
            report($exception);

            return null;
        }
    }

    /**
     * @param  int  $seconds  how long LHDN asks to wait
     */
    private function wait(string $documentId, int $seconds): void
    {
        DB::transaction(function () use ($documentId, $seconds): void {
            $document = SalesDocument::ofAnyType()->tap(UnclearCancellations::waiting(...))->lockForUpdate()->find($documentId);
            $submission = $document?->submissions()->where('status', SubmissionStatus::Accepted)->first();
            $until = now()->addSeconds($seconds);
            if ($submission?->retry_at?->isBefore($until) === true) {
                $submission->forceFill(['retry_at' => $until])->save();
            }
        });
    }

    private function stopWhenOver(string $documentId): void
    {
        DB::transaction(function () use ($documentId): void {
            $document = SalesDocument::ofAnyType()->tap(UnclearCancellations::waiting(...))->lockForUpdate()->find($documentId);
            if ($document !== null && UnclearCancellations::isOver($document)) {
                // The request stays, because LHDN may have cancelled it.
                AuditLog::ofDocument(UnclearCancellations::STOPPED, $document, user: null);
                $this->notifyIssuer->aboutCancellation($document, InvoiceAlert::CancellationNotConfirmed);
            }
        });
    }
}
