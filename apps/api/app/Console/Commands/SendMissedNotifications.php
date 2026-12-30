<?php

namespace App\Console\Commands;

use App\Jobs\SendInvoiceNotification;
use App\Models\InvoiceNotification;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Queues emails again that never reached the queue or got lost there. It only knows the emails in its own table, so it
 * never writes to anybody about an older invoice.
 */
#[Signature('invoices:send-missed-notifications')]
#[Description('Queue the emails about invoices again that should have been sent by now')]
class SendMissedNotifications extends Command
{
    // How long a new email may take to reach the queue.
    private const MINUTES_OF_GRACE = 5;

    // Longer than the job tries by itself.
    private const MINUTES_BETWEEN_STARTS = 60;

    public function handle(): int
    {
        // For all companies at once, so not with the model, which is limited to one. The job sets the company again.
        $missed = DB::table('invoice_notifications')
            ->whereNull('sent_at')
            ->where('created_at', '>', now()->subHours(InvoiceNotification::HOURS_TO_SEND))
            ->where('created_at', '<=', now()->subMinutes(self::MINUTES_OF_GRACE))
            ->where(fn (Builder $either) => $either
                ->whereNull('queued_at')
                ->orWhere('queued_at', '<=', now()->subMinutes(self::MINUTES_BETWEEN_STARTS)))
            ->orderBy('id')
            ->get(['id', 'company_id']);

        foreach ($missed as $notification) {
            SendInvoiceNotification::dispatchAndNote($notification->company_id, $notification->id);
        }
        $this->info("Queued {$missed->count()} missed emails.");

        return self::SUCCESS;
    }
}
