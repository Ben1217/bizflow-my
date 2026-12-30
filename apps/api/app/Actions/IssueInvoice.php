<?php

namespace App\Actions;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Invoicing\DocumentNumbers;
use App\Invoicing\DraftConflictException;
use App\Invoicing\IssueChecks;
use App\Jobs\SubmitInvoice;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\SalesDocument;
use App\Models\User;
use App\Stock\InvoiceStock;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Turns a draft into a final invoice: all of it happens, or nothing does.
 */
class IssueInvoice
{
    // MySQL cancels one of two transactions that wait for each other, and trying again is then enough.
    private const ATTEMPTS = 3;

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
        private readonly DocumentNumbers $documentNumbers,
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
        if (SalesDocument::isKeyUsed($key)) {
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

        $number = $this->documentNumbers->take(DocumentType::Invoice);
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
        SubmitInvoice::dispatchAfterCommitOf($invoice);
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
