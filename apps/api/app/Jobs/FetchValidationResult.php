<?php

namespace App\Jobs;

use App\Actions\CheckValidation;
use App\Models\Company;
use App\Tenancy\CurrentCompany;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\MaxAttemptsExceededException;
use Throwable;

/**
 * Asks LHDN for a day whether a submitted invoice is valid. After that the user can still ask.
 *
 * It takes IDs and not models, because a job restores models without the limit to one company, see BelongsToCompany.
 */
class FetchValidationResult implements ShouldQueue
{
    use Queueable;

    // Mistakes in the code do not go away by trying for a whole day.
    public int $maxExceptions = 3;

    public function __construct(public readonly string $companyId, public readonly string $invoiceId) {}

    public function handle(CheckValidation $checkValidation, CurrentCompany $currentCompany): void
    {
        $delay = $currentCompany->runFor(
            Company::query()->findOrFail($this->companyId),
            fn (): ?int => $checkValidation->handleWhenDue($this->invoiceId, $this->attempts()),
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
     * After an exception. The other delays are chosen in CheckValidation.
     *
     * @return list<int>
     */
    public function backoff(): array
    {
        return CheckValidation::DELAYS;
    }

    public function failed(?Throwable $exception): void
    {
        app(CurrentCompany::class)->runFor(
            Company::query()->findOrFail($this->companyId),
            fn () => app(CheckValidation::class)->giveUp($this->invoiceId, ! $exception instanceof MaxAttemptsExceededException),
        );
    }
}
