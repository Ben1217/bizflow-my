<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

#[Signature('myinvois:delete-old-logs')]
#[Description('Delete the log of calls to LHDN after 30 days')]
class DeleteOldApiLogs extends Command
{
    private const DAYS_TO_KEEP = 30;

    public function handle(): int
    {
        // For all companies at once, so not with the model, which is limited to one.
        $deleted = DB::table('myinvois_api_logs')->where('created_at', '<', now()->subDays(self::DAYS_TO_KEEP))->delete();
        $this->info("Deleted {$deleted} rows.");

        return self::SUCCESS;
    }
}
