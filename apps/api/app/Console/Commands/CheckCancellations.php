<?php

namespace App\Console\Commands;

use App\Actions\CheckCancellation;
use App\Enums\DocumentStatus;
use App\Models\Company;
use App\Models\SalesDocument;
use App\MyInvois\UnclearCancellations;
use App\Tenancy\CurrentCompany;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Asks LHDN about the cancellations without a clear answer, so that the 72 hours never run out unnoticed.
 */
#[Signature('myinvois:check-cancellations')]
#[Description('Find out whether LHDN cancelled the invoices and notes that it gave no clear answer about')]
class CheckCancellations extends Command
{
    /**
     * For each company and run, which is once a minute. LHDN recommends at most 300 status checks a minute for each client ID, and the checks of
     * new invoices need most of them: https://sdk.myinvois.hasil.gov.my/einvoicingapi/06-get-submission/ (read 2027-01-01)
     */
    private const MOST_CHECKS = 5;

    public function handle(CurrentCompany $currentCompany, CheckCancellation $checkCancellation): int
    {
        $companies = Company::query()->whereIn('id', DB::table('sales_documents')
            ->select('company_id')->where('status', DocumentStatus::Valid)->whereNotNull('cancel_requested_at'))->get();
        foreach ($companies as $company) {
            $currentCompany->runFor($company, function () use ($checkCancellation): void {
                $this->checkDue($checkCancellation);
                $this->warnWaiting($checkCancellation);
            });
        }

        return self::SUCCESS;
    }

    private function checkDue(CheckCancellation $checkCancellation): void
    {
        $due = SalesDocument::ofAnyType()->tap(UnclearCancellations::due(...))
            ->orderBy('cancel_requested_at')->orderBy('id')->limit(self::MOST_CHECKS)->pluck('id');
        foreach ($due as $id) {
            // After no answer the next one would hardly get one, so the others wait for the next run.
            if (! $this->withoutStopping(fn (): bool => $checkCancellation->handle($id))) {
                return;
            }
        }
    }

    private function warnWaiting(CheckCancellation $checkCancellation): void
    {
        foreach (SalesDocument::ofAnyType()->tap(UnclearCancellations::waiting(...))->orderBy('id')->pluck('id') as $id) {
            $this->withoutStopping(function () use ($checkCancellation, $id): bool {
                $checkCancellation->warn($id);

                return true;
            });
        }
    }

    /**
     * A mistake with one document must not hold up the others.
     *
     * @param  callable(): bool  $work
     */
    private function withoutStopping(callable $work): bool
    {
        try {
            return $work();
        } catch (Throwable $exception) {
            report($exception);

            return true;
        }
    }
}
