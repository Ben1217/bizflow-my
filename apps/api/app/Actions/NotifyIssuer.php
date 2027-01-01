<?php

namespace App\Actions;

use App\Enums\DocumentType;
use App\Enums\InvoiceAlert;
use App\Jobs\SendInvoiceNotification;
use App\Models\AuditLog;
use App\Models\InvoiceNotification;
use App\Models\SalesDocument;
use App\Models\User;
use App\Tenancy\CompanyBuilder;
use App\Tenancy\CurrentCompany;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Has an email sent to the person who issued the invoice or note, or who last corrected it. There is one for each attempt and
 * result, and trouble with it never changes the invoice or stops the sending.
 */
class NotifyIssuer
{
    private const RESPONSIBLE = ['issued', 'corrected'];

    // What starts an attempt.
    private const STARTS = [...self::RESPONSIBLE, 'send_requested'];

    private const CANCEL_REQUESTED = 'cancel_requested';

    // The audit log is ordered by microseconds, which a query would drop.
    private const MOMENT = 'Y-m-d H:i:s.u';

    public function __construct(private readonly CurrentCompany $currentCompany) {}

    /**
     * Call it where the invoice changes. Everything here happens after that is saved.
     */
    public function handle(string $invoiceId, InvoiceAlert $alert): void
    {
        // Taken now, because right after the invoice is saved somebody could already start the next attempt.
        $moment = now()->format(self::MOMENT);

        DB::afterCommit(fn () => rescue(fn () => $this->notify($invoiceId, $alert, $moment)));
    }

    /**
     * About a request to cancel, for the person who made it. Somebody who left the company is replaced by the person who is responsible for the
     * invoice. There is one email for each request and result, so calling it often does no harm.
     *
     * @param  User|null  $viewer  who sees it on the page right now, and so needs no email
     */
    public function aboutCancellation(SalesDocument $invoice, InvoiceAlert $alert, ?User $viewer = null): void
    {
        $requestedAt = $invoice->cancel_requested_at;
        $moment = now()->format(self::MOMENT);
        if ($requestedAt !== null) {
            DB::afterCommit(fn () => rescue(fn () => $this->notifyOfCancellation($invoice->id, $alert, $requestedAt, $moment, $viewer)));
        }
    }

    /**
     * That it is cancelled after all, for everybody who last heard that this was unclear. They might issue a note that is not needed.
     *
     * @param  User|null  $viewer  who sees it on the page right now, and so needs no email
     */
    public function thatItIsCancelled(string $invoiceId, ?User $viewer): void
    {
        DB::afterCommit(fn () => rescue(fn () => $this->endUncertainty($invoiceId, $viewer)));
    }

    private function endUncertainty(string $invoiceId, ?User $viewer): void
    {
        $lastEmails = InvoiceNotification::query()
            ->with('user')
            ->where('sales_document_id', $invoiceId)
            ->whereIn('result', InvoiceAlert::ABOUT_CANCELLING)
            // One that a worker is sending right now counts as sent.
            ->where(fn (CompanyBuilder $sent) => $sent->whereNotNull('sent_at')->orWhere('claimed_until', '>', now()))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get()
            ->unique('user_id');

        foreach ($lastEmails as $email) {
            $receiver = $this->member($email->user);
            if ($email->result->isUncertain() && $receiver !== null && ! $receiver->is($viewer)) {
                $this->send($invoiceId, InvoiceAlert::Cancelled, $email->audit_log_id, $receiver);
            }
        }
    }

    private function notifyOfCancellation(string $invoiceId, InvoiceAlert $alert, CarbonInterface $requestedAt, string $moment, ?User $viewer): void
    {
        // The next request is refused for as long as this one may still be on its way, so there is only one that counts in this time.
        $request = $this->actionsOn($invoiceId, [self::CANCEL_REQUESTED])
            ->where('created_at', '>=', $requestedAt->format(self::MOMENT))
            ->where('created_at', '<', $requestedAt->copy()->addSeconds(SalesDocument::SECONDS_TO_CANCEL)->format(self::MOMENT))
            ->first();
        if ($request === null || InvoiceNotification::query()->where('audit_log_id', $request->id)->where('result', $alert)->exists()) {
            return;
        }

        $receiver = $this->member($request->user) ?? $this->member($this->latest(self::RESPONSIBLE, $invoiceId, $moment)?->user);
        if ($receiver !== null && ! $receiver->is($viewer)) {
            $this->send($invoiceId, $alert, $request->id, $receiver);
        }
    }

    private function notify(string $invoiceId, InvoiceAlert $alert, string $moment): void
    {
        $attempt = $this->latest(self::STARTS, $invoiceId, $moment);
        $user = $this->member($this->latest(self::RESPONSIBLE, $invoiceId, $moment)?->user);
        if ($attempt !== null && $user !== null) {
            $this->send($invoiceId, $alert, $attempt->id, $user);
        }
    }

    private function member(?User $user): ?User
    {
        return $user?->belongsToCompany($this->currentCompany->get()) === true ? $user : null;
    }

    /**
     * @param  string  $actionId  the line in the audit log that the email is about, which gets each result only once
     */
    private function send(string $invoiceId, InvoiceAlert $alert, string $actionId, User $user): void
    {
        $notification = (new InvoiceNotification)->forceFill([
            'sales_document_id' => $invoiceId, 'user_id' => $user->id, 'audit_log_id' => $actionId, 'result' => $alert,
        ]);
        try {
            $notification->save();
        } catch (UniqueConstraintViolationException) {
            // It was already sent, or another worker sends it right now.
            return;
        }

        SendInvoiceNotification::dispatchAndNote($notification->company_id, $notification->id);
    }

    /**
     * @param  list<string>  $actions
     */
    private function latest(array $actions, string $invoiceId, string $moment): ?AuditLog
    {
        return $this->actionsOn($invoiceId, $actions)->where('created_at', '<=', $moment)->first();
    }

    /**
     * @param  list<string>  $actions
     * @return CompanyBuilder<AuditLog> the newest one first
     */
    private function actionsOn(string $invoiceId, array $actions): CompanyBuilder
    {
        return AuditLog::query()
            ->where(fn (CompanyBuilder $invoice) => $invoice->whereIn('subject_type', DocumentType::cases())->where('subject_id', $invoiceId))
            ->whereIn('action', $actions)
            ->orderByDesc('created_at')
            ->orderByDesc('id');
    }
}
