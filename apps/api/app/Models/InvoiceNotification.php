<?php

namespace App\Models;

use App\Enums\DocumentStatus;
use App\Enums\InvoiceAlert;
use App\Tenancy\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * An email about an invoice, credit note or debit note. NotifyIssuer adds it, and SendInvoiceNotification sends it.
 *
 * @property string $audit_log_id
 * @property InvoiceAlert $result
 * @property Carbon|null $queued_at
 * @property Carbon|null $claimed_until
 * @property Carbon|null $sent_at
 * @property Carbon $created_at
 */
class InvoiceNotification extends Model
{
    use BelongsToCompany, HasUlids;

    public const UPDATED_AT = null;

    // An older email would only confuse, so then the invoice page has to be enough.
    public const HOURS_TO_SEND = 24;

    /**
     * An email about cancelling can wait for the mail server while the answer changes, and would then mislead. The others tell what happened.
     */
    public function isStillTrue(): bool
    {
        return match (true) {
            $this->result->isUncertain() => $this->document?->cancel_requested_at !== null,
            $this->result === InvoiceAlert::NotCancelled => $this->document?->status === DocumentStatus::Valid,
            default => true,
        };
    }

    /**
     * An invoice or a note.
     *
     * @return BelongsTo<SalesDocument, $this>
     */
    public function document(): BelongsTo
    {
        return $this->belongsTo(SalesDocument::class, 'sales_document_id')->withoutGlobalScope(SalesDocument::ONLY_THIS_TYPE);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'result' => InvoiceAlert::class,
            'queued_at' => 'datetime',
            'claimed_until' => 'datetime',
            'sent_at' => 'datetime',
        ];
    }
}
