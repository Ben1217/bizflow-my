<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Sends an issued invoice to LHDN. Until M3 adds that, it does nothing and the invoice stays queued.
 *
 * It takes IDs and not models, because a job restores models without the limit to one company, see BelongsToCompany.
 */
class SubmitInvoice implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly string $companyId, public readonly string $invoiceId) {}

    public function handle(): void {}
}
