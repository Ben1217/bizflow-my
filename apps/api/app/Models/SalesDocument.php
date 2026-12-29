<?php

namespace App\Models;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Enums\SubmissionStatus;
use App\Invoicing\CannotCorrectException;
use App\Invoicing\DraftConflictException;
use App\Invoicing\InvoiceBalance;
use App\Invoicing\TaxSubtotal;
use App\Tenancy\BelongsToCompany;
use App\Tenancy\CompanyBuilder;
use BcMath\Number;
use Closure;
use Database\Factories\SalesDocumentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * An invoice. Only DraftInvoices may write drafts, because it works out the amounts. Only IssueInvoice may issue them.
 * Only FinishCancellation may cancel them, and only CorrectInvoice may change what an issued one says.
 *
 * @property DocumentStatus $status
 * @property Carbon|null $issue_date
 * @property Carbon|null $due_date
 * @property numeric-string $total_excluding_tax
 * @property numeric-string $total_tax
 * @property numeric-string $total_including_tax
 * @property numeric-string $rounding
 * @property numeric-string $total_payable
 * @property array<string, mixed>|null $company_snapshot
 * @property array<string, mixed>|null $customer_snapshot
 * @property int|null $issue_version
 * @property Carbon|null $queued_at when it was issued, or sent again by the user
 * @property Carbon|null $resumed_at when the watchdog last started a lost job again
 * @property Carbon|null $cancel_requested_at set while LHDN may have cancelled it without our knowing
 * @property Carbon|null $cancelled_at
 * @property numeric-string|null $amount_paid only when it is loaded with withAmountPaid()
 */
#[Fillable(['customer_id', 'due_date', 'payment_terms', 'notes', 'round_to_five_sen'])]
#[Hidden(['company_snapshot', 'customer_snapshot'])]
class SalesDocument extends Model
{
    /** @use HasFactory<SalesDocumentFactory> */
    use BelongsToCompany, HasFactory, HasUlids;

    // What InvoiceResource shows beside the document itself.
    public const SHOWN_RELATIONS = ['customer', 'lines.product', 'payments', 'submissions'];

    private const NOTHING_PAID = '0.00';

    // What may still change once it is issued.
    private const CHANGES_AFTER_ISSUE = [
        'status', 'version', 'updated_at', 'queued_at', 'resumed_at', 'cancel_reason', 'cancel_requested_at', 'cancelled_at',
    ];

    // What a correction may change as well. The rest, such as the number and the issue date, stays as it was issued.
    private const CHANGES_IN_CORRECTION = [
        'customer_id', 'due_date', 'payment_terms', 'notes', 'round_to_five_sen', 'total_excluding_tax', 'total_tax',
        'total_including_tax', 'rounding', 'total_payable', 'company_snapshot', 'customer_snapshot',
    ];

    // The invoice that is being corrected right now, see whileCorrecting().
    private static ?string $correctedId = null;

    // From when LHDN found it valid: https://sdk.myinvois.hasil.gov.my/einvoicingapi/03-cancel-document/ (read 2026-12-27)
    private const HOURS_TO_CANCEL = 72;

    // Longer than one try can take, with two logins and two requests that all time out.
    private const SECONDS_TO_CANCEL = 120;

    // The server clock is in UTC, which is still on the day before during the Malaysian morning.
    public const TIME_ZONE = 'Asia/Kuala_Lumpur';

    protected $attributes = [
        'type' => DocumentType::Invoice->value,
        'status' => DocumentStatus::Draft->value,
        'version' => 1,
    ];

    protected static function booted(): void
    {
        static::updating(function (SalesDocument $document): void {
            $isCorrected = self::isBeingCorrected($document->id) && $document->getOriginal('status')->canBeCorrected();
            $allowed = [...self::CHANGES_AFTER_ISSUE, ...($isCorrected ? self::CHANGES_IN_CORRECTION : [])];
            $isAllowed = array_diff(array_keys($document->getDirty()), $allowed) === []
                && $document->status !== DocumentStatus::Draft;

            if (! $isAllowed) {
                $document->refuseIfIssued();
            }
        });
        static::deleting(fn (SalesDocument $document) => $document->refuseIfIssued());
    }

    /**
     * Opens the lock on one invalid or rejected invoice and its lines. It always closes again, also after an error. Only
     * CorrectInvoice may call it.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $change
     * @return TResult
     */
    public static function whileCorrecting(self $invoice, Closure $change): mixed
    {
        if (self::$correctedId !== null) {
            throw new LogicException('Another invoice is already being corrected.');
        }

        self::$correctedId = $invoice->id;
        try {
            return $change();
        } finally {
            self::$correctedId = null;
        }
    }

    public static function isBeingCorrected(string $id): bool
    {
        return self::$correctedId === $id;
    }

    /**
     * The date for new documents, as YYYY-MM-DD.
     */
    public static function today(): string
    {
        return now(self::TIME_ZONE)->toDateString();
    }

    /**
     * Call it on a locked document, or another request could still change it.
     *
     * @param  int  $version  the version that the user saw
     *
     * @throws DraftConflictException
     */
    public function refuseUnlessDraft(int $version): void
    {
        if ($this->status !== DocumentStatus::Draft) {
            throw DraftConflictException::notDraft();
        }
        if ($this->version !== $version) {
            throw DraftConflictException::staleVersion();
        }
    }

    /**
     * Call it on a locked invoice, or another request could still change it.
     *
     * @param  int  $version  the version that the user saw
     *
     * @throws CannotCorrectException
     */
    public function refuseUnlessCorrectable(int $version): void
    {
        if (! $this->status->canBeCorrected()) {
            throw CannotCorrectException::notRefused();
        }
        if ($this->version !== $version) {
            throw CannotCorrectException::staleVersion();
        }
        if ($this->cancel_requested_at !== null) {
            throw CannotCorrectException::beingCancelled();
        }
        if ($this->submissions->contains(fn (MyInvoisSubmission $attempt): bool => $attempt->status === SubmissionStatus::Pending
            || $attempt->locked_until?->isFuture() === true)) {
            throw CannotCorrectException::beingSent();
        }
    }

    /**
     * A last guard for mistakes in the code. Users get a DraftConflictException before it comes to this.
     */
    private function refuseIfIssued(): void
    {
        if ($this->getOriginal('status') !== DocumentStatus::Draft) {
            throw new LogicException('An issued document is never changed or deleted.');
        }
    }

    /**
     * An issued document keeps the name that the customer had then.
     */
    public function customerName(): ?string
    {
        return $this->customer_snapshot['name'] ?? $this->customer?->name;
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * @return HasMany<SalesDocumentLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(SalesDocumentLine::class)->orderBy('position');
    }

    /**
     * In the order they were recorded, the voided ones too.
     *
     * @return HasMany<Payment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class)->orderBy('id');
    }

    /**
     * The attempts to get it to LHDN, with the latest one first.
     *
     * @return HasMany<MyInvoisSubmission, $this>
     */
    public function submissions(): HasMany
    {
        return $this->hasMany(MyInvoisSubmission::class)->orderByDesc('id');
    }

    /**
     * What LHDN confirmed, or null unless the invoice is valid now.
     */
    public function validSubmission(): ?MyInvoisSubmission
    {
        return $this->status === DocumentStatus::Valid
            ? $this->submissions->firstWhere('status', SubmissionStatus::Accepted)
            : null;
    }

    /**
     * Until when LHDN allows cancelling, or null when that does not matter or is not known.
     */
    public function cancellableUntil(): ?Carbon
    {
        return $this->validSubmission()?->validated_at?->copy()->addHours(self::HOURS_TO_CANCEL);
    }

    /**
     * What LHDN accepted, or null when the invoice is cancelled or LHDN does not have it as it is now. After a
     * correction it only has the older version.
     */
    public function acceptedSubmission(): ?MyInvoisSubmission
    {
        $latest = $this->submissions->first();

        return $this->status !== DocumentStatus::Cancelled && $latest?->status === SubmissionStatus::Accepted ? $latest : null;
    }

    public function isTooLateToCancel(): bool
    {
        return $this->cancellableUntil()?->isBefore(now()) ?? false;
    }

    /**
     * Whether a request to LHDN may still be on its way.
     */
    public function isBeingCancelled(): bool
    {
        return $this->cancel_requested_at?->copy()->addSeconds(self::SECONDS_TO_CANCEL)->isFuture() ?? false;
    }

    /**
     * Uses the sum of withAmountPaid() when the query added it, or else the payments themselves.
     */
    public function balance(): InvoiceBalance
    {
        $paid = array_key_exists('amount_paid', $this->attributes)
            ? new Number($this->amount_paid ?? self::NOTHING_PAID)
            : $this->payments->whereNull('voided_at')->reduce(
                fn (Number $sum, Payment $payment): Number => $sum->add($payment->amount),
                new Number(self::NOTHING_PAID),
            );

        return new InvoiceBalance(new Number($this->total_payable), $paid);
    }

    /**
     * Lets the database add up the payments, for lists that do not show the payments themselves.
     *
     * @param  CompanyBuilder<self>  $query
     */
    #[Scope]
    protected function withAmountPaid(CompanyBuilder $query): void
    {
        $query->withSum(['payments as amount_paid' => fn (Builder $payments) => $payments->whereNull('voided_at')], 'amount');
    }

    /**
     * Added up from the saved lines, in the order of LHDN's codes. Lines without a tax rate are left out.
     *
     * @return list<TaxSubtotal>
     */
    public function taxSubtotals(): array
    {
        $subtotals = [];
        foreach ($this->lines as $line) {
            if ($line->tax_type_code === null) {
                continue;
            }
            $code = $line->tax_type_code->value;
            $soFar = $subtotals[$code] ?? null;
            $subtotals[$code] = new TaxSubtotal(
                $line->tax_type_code,
                (new Number($line->taxable))->add($soFar->taxable ?? 0),
                (new Number($line->tax))->add($soFar->tax ?? 0),
            );
        }

        // As text, or PHP would compare "01" and "E" as different kinds of values.
        ksort($subtotals, SORT_STRING);

        return array_values($subtotals);
    }

    /**
     * Finds invoices by a part of their number or of the customer's name. An empty text finds them all.
     *
     * @param  CompanyBuilder<self>  $query
     */
    #[Scope]
    protected function matching(CompanyBuilder $query, string $search): void
    {
        if ($search === '') {
            return;
        }

        // In LIKE, % and _ stand for any text, so they are escaped to search for the characters themselves.
        $pattern = '%'.addcslashes($search, '\\%_').'%';

        $query->where(fn (Builder $either) => $either
            ->where('number', 'like', $pattern)
            ->orWhereHas('customer', fn (Builder $customer) => $customer->where('name', 'like', $pattern)));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => DocumentType::class,
            'status' => DocumentStatus::class,
            'issue_date' => 'date',
            'due_date' => 'date',
            'round_to_five_sen' => 'boolean',
            'total_excluding_tax' => 'decimal:2',
            'total_tax' => 'decimal:2',
            'total_including_tax' => 'decimal:2',
            'rounding' => 'decimal:2',
            'total_payable' => 'decimal:2',
            'version' => 'integer',
            'company_snapshot' => 'encrypted:array',
            'customer_snapshot' => 'encrypted:array',
            'issue_version' => 'integer',
            'queued_at' => 'datetime',
            'resumed_at' => 'datetime',
            'cancel_requested_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }
}
