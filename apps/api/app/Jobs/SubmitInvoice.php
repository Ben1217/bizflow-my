<?php

namespace App\Jobs;

use App\Actions\SubmitToMyInvois;
use App\Enums\SubmissionProblem;
use App\Models\Company;
use App\Tenancy\CurrentCompany;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\MaxAttemptsExceededException;
use Throwable;

/**
 * Sends an issued invoice to LHDN, and tries again for a day while LHDN cannot be reached. Running it twice does no
 * harm, see SubmitToMyInvois.
 *
 * It takes IDs and not models, because a job restores models without the limit to one company, see BelongsToCompany.
 */
class SubmitInvoice implements ShouldQueue
{
    use Queueable;

    // Mistakes in the code do not go away by trying for a whole day.
    public int $maxExceptions = 3;

    public function __construct(public readonly string $companyId, public readonly string $invoiceId) {}

    public function handle(SubmitToMyInvois $submitToMyInvois, CurrentCompany $currentCompany): void
    {
        $delay = $currentCompany->runFor(
            Company::query()->findOrFail($this->companyId),
            fn (): ?int => $submitToMyInvois->handle($this->invoiceId, $this->attempts()),
        );

        if ($delay !== null) {
            $this->release($delay);
        }
    }

    public function retryUntil(): CarbonInterface
    {
        return now()->addDay();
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
