<?php

namespace App\Actions;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Invoicing\DraftConflictException;
use App\Invoicing\IssueChecks;
use App\Jobs\SubmitInvoice;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\DocumentSequence;
use App\Models\SalesDocument;
use App\Models\User;
use App\Stock\InvoiceStock;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Turns a draft into a final invoice: all of it happens, or nothing does.
 */
class IssueInvoice
{
    // MySQL cancels one of two transactions that wait for each other, and trying again is then enough.
    private const ATTEMPTS = 3;

    private const NUMBER_FORMAT = '%s-%06d';

    // Short enough for our column, which holds 50 characters.
    private const PREFIX_PATTERN = '/\A[A-Za-z0-9-]{1,20}\z/';

    public const COMPANY_DETAILS = [
        'name', 'tin', 'registration_type', 'registration_number', 'sst_number', 'msic_code', 'address_line_1',
        'address_line_2', 'address_line_3', 'postcode', 'city', 'state', 'country_code', 'phone', 'email',
    ];

    public const CUSTOMER_DETAILS = [
        'name', 'tin', 'id_type', 'id_value', 'sst_number', 'phone', 'email', 'address_line_1', 'address_line_2',
        'address_line_3', 'postcode', 'city', 'state', 'country_code', 'is_general_public',
    ];

    public function __construct(
        private readonly IssueChecks $issueChecks,
        private readonly InvoiceStock $invoiceStock,
    ) {}

    /**
     * @param  string  $key  the same key and version again return the invoice that they issued before
     *
     * @throws DraftConflictException
     * @throws ValidationException
     */
    public function handle(SalesDocument $document, int $version, string $key, User $user): SalesDocument
    {
        try {
            return $this->issueOnce($document, $version, $key, $user);
        } catch (UniqueConstraintViolationException $exception) {
            // Another invoice took the key after the check below, at the same moment. Everything here is undone by now.
            $this->refuseUsedKey($key);

            throw $exception;
        }
    }

    private function issueOnce(SalesDocument $document, int $version, string $key, User $user): SalesDocument
    {
        return DB::transaction(function () use ($document, $version, $key, $user): SalesDocument {
            // Locked, so that of two requests at the same moment the second one sees what the first one did.
            $invoice = SalesDocument::query()->lockForUpdate()->findOrFail($document->id);
            $invoice->load(SalesDocument::SHOWN_RELATIONS);
            if ($invoice->issue_key === $key) {
                $this->refuseOtherVersion($invoice, $version);

                return $invoice;
            }

            $invoice->refuseUnlessDraft($version);
            $this->refuseUsedKey($key);
            $this->issue($invoice, $version, $key, $user);

            return $invoice;
        }, self::ATTEMPTS);
    }

    private function refuseOtherVersion(SalesDocument $invoice, int $version): void
    {
        if ($invoice->issue_version !== $version) {
            throw ValidationException::withMessages([
                'idempotency_key' => 'This Idempotency-Key was already used for another version of this invoice.',
            ]);
        }
    }

    private function refuseUsedKey(string $key): void
    {
        if (SalesDocument::query()->where('issue_key', $key)->exists()) {
            throw ValidationException::withMessages([
                'idempotency_key' => 'This Idempotency-Key was already used for another invoice.',
            ]);
        }
    }

    private function issue(SalesDocument $invoice, int $version, string $key, User $user): void
    {
        // Read again in here, because the company of the request was loaded before the invoice was locked.
        $company = Company::query()->findOrFail($invoice->company_id);
        $today = SalesDocument::today();
        $this->issueChecks->refuseIncomplete($invoice, $company, $today);
        $this->issueChecks->refuseWrongAmounts($invoice);

        $number = $this->takeNumber($invoice);
        $this->invoiceStock->take($invoice, $number, $user);

        $invoice->forceFill([
            'number' => $number,
            'status' => DocumentStatus::Queued,
            'issue_date' => $today,
            'version' => $invoice->version + 1,
            'company_snapshot' => $company->only(self::COMPANY_DETAILS),
            'customer_snapshot' => $invoice->customer?->only(self::CUSTOMER_DETAILS),
            'issue_key' => $key,
            'issue_version' => $version,
            'queued_at' => now(),
        ])->save();
        $this->issueChecks->refuseIfTooLarge($invoice);
        $this->addAuditLog($invoice, $user);

        // The worker could otherwise look for the invoice before it is there, or get one that was rolled back.
        DB::afterCommit(fn () => $this->send($invoice));
    }

    /**
     * The invoice is issued by now, so trouble with the queue is no reason to say that it failed. The watchdog sends it
     * later.
     */
    private function send(SalesDocument $invoice): void
    {
        rescue(function () use ($invoice): void {
            SubmitInvoice::dispatch($invoice->company_id, $invoice->id);
        });
    }

    private function takeNumber(SalesDocument $invoice): string
    {
        $this->addMissingSequence($invoice);
        $sequence = DocumentSequence::query()
            ->where('document_type', DocumentType::Invoice)
            ->lockForUpdate()
            ->firstOrFail();

        $number = $sequence->next_number;
        $sequence->forceFill(['next_number' => $number + 1])->save();

        return sprintf(self::NUMBER_FORMAT, $this->numberPrefix(), $number);
    }

    private function numberPrefix(): string
    {
        $prefix = config('invoicing.number_prefix');
        if (! is_string($prefix) || preg_match(self::PREFIX_PATTERN, $prefix) !== 1) {
            throw new LogicException('INVOICE_NUMBER_PREFIX must be 1 to 20 letters, digits or hyphens.');
        }

        return $prefix;
    }

    /**
     * Added before it is locked, because locking a row that is missing would block the first invoices of other
     * companies. Not added again, because that locks the row for reading, and then two requests that both go on to
     * change it wait for each other.
     */
    private function addMissingSequence(SalesDocument $invoice): void
    {
        if (DocumentSequence::query()->where('document_type', DocumentType::Invoice)->exists()) {
            return;
        }

        // "OrIgnore", because another request could have added it since.
        DocumentSequence::query()->insertOrIgnore([
            'id' => (new DocumentSequence)->newUniqueId(),
            'company_id' => $invoice->company_id,
            'document_type' => DocumentType::Invoice->value,
            'next_number' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function addAuditLog(SalesDocument $invoice, User $user): void
    {
        (new AuditLog)->forceFill([
            'user_id' => $user->id,
            'action' => 'issued',
            'subject_type' => DocumentType::Invoice->value,
            'subject_id' => $invoice->id,
            'details' => ['number' => $invoice->number],
        ])->save();
    }
}
