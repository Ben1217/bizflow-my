<?php

namespace App\Jobs;

use App\Mail\InvoiceNeedsYou;
use App\Models\Company;
use App\Models\InvoiceNotification;
use App\Tenancy\CurrentCompany;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Throwable;

/**
 * Sends one email about an invoice. Running it twice does no harm. Only when the mail server takes the email and the
 * worker then dies, the email can come twice.
 *
 * It takes IDs and not models, because a job restores models without the limit to one company, see BelongsToCompany. The
 * address is read at the last moment, so neither the queue nor its log of failed jobs has it.
 */
class SendInvoiceNotification implements ShouldQueue
{
    use Queueable;

    // With the waits below that is about 21 minutes. The command for missed emails waits an hour, so the two never mix.
    public int $tries = 4;

    // Longer than a job may run (Horizon's timeout is 60), and shorter than the queue waits for it (retry_after is 90).
    private const CLAIM_SECONDS = 80;

    public function __construct(public readonly string $companyId, public readonly string $notificationId) {}

    /**
     * Noted only once it is queued, so that the command queues it later when the queue cannot be reached now.
     */
    public static function dispatchAndNote(string $companyId, string $notificationId): void
    {
        self::dispatch($companyId, $notificationId);
        DB::table('invoice_notifications')->where('id', $notificationId)->where('company_id', $companyId)->update(['queued_at' => now()]);
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [60, 300, 900];
    }

    public function handle(CurrentCompany $currentCompany): void
    {
        $company = Company::query()->findOrFail($this->companyId);
        $currentCompany->runFor($company, function () use ($company): void {
            $notification = $this->claim();
            if ($notification?->user?->belongsToCompany($company) === true && $notification->isStillTrue()) {
                $this->send($notification);
            }
        });
    }

    /**
     * Makes sure that only one worker at a time sends it.
     */
    private function claim(): ?InvoiceNotification
    {
        $claimed = InvoiceNotification::query()
            ->whereKey($this->notificationId)
            ->whereNull('sent_at')
            ->where('created_at', '>', now()->subHours(InvoiceNotification::HOURS_TO_SEND))
            ->where(fn ($free) => $free->whereNull('claimed_until')->orWhere('claimed_until', '<=', now()))
            ->update(['claimed_until' => now()->addSeconds(self::CLAIM_SECONDS)]);

        return $claimed === 1 ? InvoiceNotification::query()->with(['document', 'user'])->findOrFail($this->notificationId) : null;
    }

    private function send(InvoiceNotification $notification): void
    {
        try {
            Mail::to($notification->user)->send(new InvoiceNeedsYou($notification));
        } catch (Throwable $exception) {
            $notification->forceFill(['claimed_until' => null])->save();

            // Without the original, because a mail server can repeat the address in its answer.
            throw new RuntimeException("The email {$notification->id} could not be sent: ".$exception::class);
        }

        $notification->forceFill(['claimed_until' => null, 'sent_at' => now()])->save();
    }
}
