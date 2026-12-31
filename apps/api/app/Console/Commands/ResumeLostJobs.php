<?php

namespace App\Console\Commands;

use App\Enums\DocumentStatus;
use App\Jobs\FetchValidationResult;
use App\Jobs\SubmitInvoice;
use App\Models\Company;
use App\Models\SalesDocument;
use App\MyInvois\WaitingInvoices;
use App\Tenancy\CurrentCompany;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * The watchdog. An invoice, credit note or debit note waits in the database, but its job is only in Redis and can get lost
 * there. Starting one too
 * many does no harm, see SubmitToMyInvois.
 */
#[Signature('myinvois:resume-lost-jobs')]
#[Description('Start the jobs again that should have sent or checked an invoice or a note by now')]
class ResumeLostJobs extends Command
{
    public function handle(CurrentCompany $currentCompany): int
    {
        $companies = Company::query()->whereIn('id', DB::table('myinvois_connections')->select('company_id'))->get();
        $started = $companies->sum(fn (Company $company): int => $currentCompany->runFor($company, $this->resumeAll(...)));
        $this->info("Started {$started} lost jobs again.");

        return self::SUCCESS;
    }

    private function resumeAll(): int
    {
        return SalesDocument::ofAnyType()->tap(WaitingInvoices::lost(...))->orderBy('id')->pluck('id')
            ->filter(fn (string $id): bool => $this->resume($id))
            ->count();
    }

    private function resume(string $id): bool
    {
        return DB::transaction(function () use ($id): bool {
            // Asked again with a lock, because its job may have come back or another watchdog was faster.
            $invoice = SalesDocument::ofAnyType()->tap(WaitingInvoices::lost(...))->lockForUpdate()->find($id);
            $deadline = $invoice === null ? null : WaitingInvoices::deadline($invoice);
            if ($invoice === null || $deadline === null) {
                return false;
            }

            $job = $invoice->status === DocumentStatus::Submitted
                ? new FetchValidationResult($invoice->company_id, $invoice->id)
                : new SubmitInvoice($invoice->company_id, $invoice->id);
            // Queued before it is noted, so that the next run tries again when the queue cannot be reached.
            dispatch($job->until($deadline));

            // For the user nothing has changed.
            $invoice->timestamps = false;
            $invoice->forceFill(['resumed_at' => now()])->save();

            return true;
        });
    }
}
