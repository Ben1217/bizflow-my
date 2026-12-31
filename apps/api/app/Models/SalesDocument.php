<?php

namespace App\Models;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Enums\SubmissionStatus;
use App\Invoicing\CannotCorrectException;
use App\Invoicing\DraftConflictException;
use App\Invoicing\InvoiceBalance;
use App\Invoicing\NoteRefusedException;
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
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use LogicException;
use stdClass;

/**
 * An invoice. Queries only find invoices, because CreditNote and DebitNote use the same table for their own types. Only
 * ofAnyType() finds them all.
 *
 * Only DraftInvoices may write drafts, because it works out the amounts. Only IssueInvoice may issue them.
 * Only FinishCancellation may cancel them, and only CorrectInvoice may change what an issued one says.
 *
 * @property DocumentType $type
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
 * @property numeric-string|null $amount_paid only when it is loaded with withBalanceSums()
 * @property numeric-string|null $amount_credited only when it is loaded with withBalanceSums()
 * @property numeric-string|null $amount_debited only when it is loaded with withBalanceSums()
 */
#[Fillable(['customer_id', 'due_date', 'payment_terms', 'notes', 'round_to_five_sen'])]
#[Hidden(['company_snapshot', 'customer_snapshot'])]
class SalesDocument extends Model
{
    /** @use HasFactory<SalesDocumentFactory> */
    use BelongsToCompany, HasFactory, HasUlids;

    // What InvoiceResource shows beside the document itself.
    public const SHOWN_RELATIONS = ['customer', 'lines.product', 'payments', 'submissions', 'creditNotes.lines', 'debitNotes.lines'];

    private const NOTHING = '0.00';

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

    // What each model of this table creates and finds.
    protected const TYPE = DocumentType::Invoice;

    public const ONLY_THIS_TYPE = 'type';

    protected $attributes = [
        'type' => DocumentType::Invoice->value,
        'status' => DocumentStatus::Draft->value,
        'version' => 1,
    ];

    protected static function booted(): void
    {
        // Without it, a note could be paid, corrected or sent to LHDN as if it were an invoice.
        static::addGlobalScope(self::ONLY_THIS_TYPE, fn (Builder $query) => $query->where($query->qualifyColumn('type'), static::TYPE));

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
     * Finds invoices and notes, each as its own model. Only for what works the same way for all of them, such as sending
     * them to LHDN.
     *
     * @return CompanyBuilder<self>
     */
    public static function ofAnyType(): CompanyBuilder
    {
        // Not self::query(), which would only look for notes when a note calls this.
        return SalesDocument::query()->withoutGlobalScope(self::ONLY_THIS_TYPE);
    }

    /**
     * @param  array<string, mixed>|stdClass  $attributes
     * @param  string|null  $connection
     */
    public function newFromBuilder($attributes = [], $connection = null): static
    {
        $attributes = (array) $attributes;
        $type = DocumentType::tryFrom($attributes['type'] ?? '');
        if ($type === null || $type === static::TYPE) {
            return parent::newFromBuilder($attributes, $connection);
        }

        /** @var static $document only ofAnyType() finds another type, and it promises no more than a SalesDocument */
        $document = (new ($type->model()))->newFromBuilder($attributes, $connection);

        return $document;
    }

    /**
     * Reads it again and locks it. The invoice of a note comes first, as everywhere else, so that a payment or another
     * note waits for this. Call it before anything else in the transaction is read.
     */
    public function lockAgain(): self
    {
        if (! $this instanceof Note) {
            return SalesDocument::query()->lockForUpdate()->findOrFail($this->id);
        }

        $invoice = SalesDocument::query()->lockForUpdate()->findOrFail($this->original_document_id);

        return self::ofAnyType()->lockForUpdate()->findOrFail($this->id)->setRelation('invoice', $invoice);
    }

    /**
     * The status of a document of any type, for the guard of its lines.
     */
    public static function statusOf(string $id): ?DocumentStatus
    {
        return self::ofAnyType()->whereKey($id)->first(['status'])?->status;
    }

    /**
     * Whether an invoice or a note was issued with this key, because they share the column.
     */
    public static function isKeyUsed(string $key): bool
    {
        return self::ofAnyType()->where('issue_key', $key)->exists();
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
     * Whether it can have a credit or debit note now. While LHDN is asked to cancel the invoice, that may already have happened.
     */
    public function canHaveNotes(): bool
    {
        return $this->status === DocumentStatus::Valid && $this->cancel_requested_at === null;
    }

    /**
     * Call it on a locked invoice, or another request could still change it.
     *
     * @throws NoteRefusedException
     */
    public function refuseUnlessNotesAllowed(DocumentType $type): void
    {
        if (! $this->canHaveNotes()) {
            throw $this->status === DocumentStatus::Valid ? NoteRefusedException::beingCancelled($type) : NoteRefusedException::notValid($type);
        }
        if (! MyInvoisConnection::query()->exists()) {
            throw NoteRefusedException::notConnected($type);
        }
        if ($type === DocumentType::CreditNote) {
            $this->refuseWhileDebitNoteIsUnclear();
        }
    }

    /**
     * A debit note that LHDN was asked to cancel may already be gone there, so nothing can count on its amount.
     *
     * @throws NoteRefusedException
     */
    public function refuseWhileDebitNoteIsUnclear(?DebitNote $except = null): void
    {
        $unclear = $this->activeDebitNotes()->first(
            fn (DebitNote $debit): bool => $debit->cancel_requested_at !== null && ! $debit->is($except),
        );
        if ($unclear !== null) {
            throw NoteRefusedException::unclear((string) $unclear->number);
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
        // Named, because it would follow the name of the model, and a note has another one.
        return $this->hasMany(SalesDocumentLine::class, 'sales_document_id')->orderBy('position');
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
     * In the order they were issued, the cancelled ones too.
     *
     * @return HasMany<CreditNote, $this>
     */
    public function creditNotes(): HasMany
    {
        return $this->hasMany(CreditNote::class, 'original_document_id')->orderBy('id');
    }

    /**
     * The ones that count.
     *
     * @return Collection<int, CreditNote>
     */
    public function activeCreditNotes(): Collection
    {
        return $this->creditNotes->where('status', '!=', DocumentStatus::Cancelled);
    }

    /**
     * In the order they were issued, the cancelled ones too.
     *
     * @return HasMany<DebitNote, $this>
     */
    public function debitNotes(): HasMany
    {
        return $this->hasMany(DebitNote::class, 'original_document_id')->orderBy('id');
    }

    /**
     * The ones that count.
     *
     * @return Collection<int, DebitNote>
     */
    public function activeDebitNotes(): Collection
    {
        return $this->debitNotes->where('status', '!=', DocumentStatus::Cancelled);
    }

    /**
     * What credit notes can still take off, whether it is paid or not.
     */
    public function payableLeft(): Number
    {
        return (new Number($this->total_payable))
            ->add($this->sum($this->activeDebitNotes()->pluck('total_payable')->all()))
            ->sub($this->sum($this->activeCreditNotes()->pluck('total_payable')->all()));
    }

    /**
     * The attempts to get it to LHDN, with the latest one first.
     *
     * @return HasMany<MyInvoisSubmission, $this>
     */
    public function submissions(): HasMany
    {
        return $this->hasMany(MyInvoisSubmission::class, 'sales_document_id')->orderByDesc('id');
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
     * Uses the sums of withBalanceSums() when the query added them, or else the payments and notes themselves.
     */
    public function balance(): InvoiceBalance
    {
        $hasSums = array_key_exists('amount_paid', $this->attributes);

        return new InvoiceBalance(
            totalPayable: new Number($this->total_payable),
            amountPaid: $hasSums
                ? new Number($this->amount_paid ?? self::NOTHING)
                : $this->sum($this->payments->whereNull('voided_at')->pluck('amount')->all()),
            amountCredited: $hasSums
                ? new Number($this->amount_credited ?? self::NOTHING)
                : $this->sum($this->activeCreditNotes()->pluck('total_payable')->all()),
            amountDebited: $hasSums
                ? new Number($this->amount_debited ?? self::NOTHING)
                : $this->sum($this->activeDebitNotes()->pluck('total_payable')->all()),
        );
    }

    /**
     * @param  array<numeric-string>  $amounts
     */
    private function sum(array $amounts): Number
    {
        return array_reduce($amounts, fn (Number $sum, string $amount): Number => $sum->add($amount), new Number(self::NOTHING));
    }

    /**
     * Lets the database add up the payments and notes, for lists that do not show them.
     *
     * @param  CompanyBuilder<self>  $query
     */
    #[Scope]
    protected function withBalanceSums(CompanyBuilder $query): void
    {
        $isActive = fn (Builder $notes) => $notes->where('status', '!=', DocumentStatus::Cancelled);

        $query
            ->withSum(['payments as amount_paid' => fn (Builder $payments) => $payments->whereNull('voided_at')], 'amount')
            ->withSum(['creditNotes as amount_credited' => $isActive], 'total_payable')
            ->withSum(['debitNotes as amount_debited' => $isActive], 'total_payable');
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
