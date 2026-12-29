<?php

namespace App\Jobs;

use App\Actions\SubmitToMyInvois;
use App\Enums\SubmissionProblem;
use App\Models\Company;
use App\Models\SalesDocument;
use App\Tenancy\CurrentCompany;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Sends an issued invoice to LHDN, and tries again for a day while LHDN cannot be reached. Running it twice does no
 * harm, see SubmitToMyInvois.
 *
 * It takes IDs and not models, because a job restores models without the limit to one company, see BelongsToCompany.
 */
class SubmitInvoice implements ShouldQueue
{
    use Queueable, TriesForADay;

    // Mistakes in the code do not go away by trying for a whole day.
    public int $maxExceptions = 3;

    public function __construct(public readonly string $companyId, public readonly string $invoiceId) {}

    /**
     * The worker could otherwise look for the invoice before it is there, or get one that was rolled back. By then the
     * invoice is saved, so trouble with the queue is no reason to say that it failed. The watchdog sends it later.
     */
    public static function dispatchAfterCommitOf(SalesDocument $invoice): void
    {
        DB::afterCommit(fn () => rescue(function () use ($invoice): void {
            self::dispatch($invoice->company_id, $invoice->id);
        }));
    }

    public function handle(SubmitToMyInvois $submitToMyInvois, CurrentCompany $currentCompany): void
    {
        $delay = $currentCompany->runFor(
            Company::query()->findOrFail($this->companyId),
            fn (): ?int => $submitToMyInvois->handle($this->invoiceId, $this->attempts(), $this->job?->retryUntil()),
        );

        if ($delay !== null) {
            $this->release($delay);
        }
    }

    /**
     * After an exception. The other delays are chosen in SubmitToMyInvois.
     *
     * @return list<int>
     */
    public function backoff(): array
    {
        return SubmitToMyInvois::RETRY_DELAYS;
    }

    public function failed(?Throwable $exception): void
    {
        $problem = $exception instanceof MaxAttemptsExceededException ? SubmissionProblem::Unavailable : SubmissionProblem::Unexpected;

        app(CurrentCompany::class)->runFor(
            Company::query()->findOrFail($this->companyId),
            fn () => app(SubmitToMyInvois::class)->giveUp($this->invoiceId, $problem),
        );
    }
}
