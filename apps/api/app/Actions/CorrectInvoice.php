<?php

namespace App\Actions;

use App\Enums\DocumentStatus;
use App\Enums\SubmissionStatus;
use App\Invoicing\CannotCorrectException;
use App\Invoicing\InvoiceContent;
use App\Invoicing\IssueChecks;
use App\Invoicing\PrepareCorrection;
use App\Jobs\SubmitInvoice;
use App\Models\AuditLog;
use App\Models\MyInvoisSubmission;
use App\Models\SalesDocument;
use App\Models\SalesDocumentCorrection;
use App\Models\SalesDocumentLine;
use App\Models\User;
use App\Stock\InvoiceStock;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Replaces what an invoice says after LHDN refused it, and sends it again under the same number: all of it happens, or
 * nothing does. The older version and the older attempts are kept.
 *
 * @phpstan-import-type CorrectionInput from PrepareCorrection
 */
class CorrectInvoice
{
    // MySQL cancels one of two transactions that wait for each other, and trying again is then enough.
    private const ATTEMPTS = 3;

    private const KEPT = [
        'customer_id', 'payment_terms', 'notes', 'round_to_five_sen', 'total_excluding_tax', 'total_tax', 'total_including_tax',
        'rounding', 'total_payable', 'company_snapshot', 'customer_snapshot',
    ];

    private const KEPT_ON_LINES = [
        'position', 'product_id', 'description', 'classification_code', 'unit_code', 'quantity', 'unit_price', 'discount',
        'tax_rate_id', 'tax_name', 'tax_type_code', 'tax_percentage', 'tax_exemption_reason', 'gross', 'taxable', 'tax', 'total',
    ];

    public function __construct(
        private readonly PrepareCorrection $prepareCorrection,
        private readonly InvoiceContent $invoiceContent,
        private readonly IssueChecks $issueChecks,
        private readonly InvoiceStock $invoiceStock,
    ) {}

    /**
     * @param  int  $version  the version that the user saw
     * @param  string  $key  the same key and version again return the invoice without correcting it a second time
     * @param  CorrectionInput  $input
     *
     * @throws CannotCorrectException
     * @throws ValidationException
     */
    public function handle(SalesDocument $document, int $version, string $key, array $input, User $user): SalesDocument
    {
        try {
            return $this->correctOnce($document, $version, $key, $input, $user);
        } catch (UniqueConstraintViolationException $exception) {
            // Another invoice took the key at the same moment. Corrections of this one wait for each other.
            if (SalesDocumentCorrection::query()->where('correction_key', $key)->exists()) {
                throw $this->keyUsed('invoice');
            }

            throw $exception;
        }
    }

    /**
     * @param  CorrectionInput  $input
     */
    private function correctOnce(SalesDocument $document, int $version, string $key, array $input, User $user): SalesDocument
    {
        return DB::transaction(function () use ($document, $version, $key, $input, $user): SalesDocument {
            // Locked before anything else is read, so that of two requests at the same moment the second one sees what the
            // first one did. Payments, cancelling and sending lock the invoice too.
            $invoice = SalesDocument::query()->lockForUpdate()->findOrFail($document->id);
            $earlier = SalesDocumentCorrection::query()->where('correction_key', $key)->first();
            if ($earlier === null) {
                $invoice->refuseUnlessCorrectable($version);
                $invoice = $this->correct($invoice, $key, $input, $user);
            } elseif ($earlier->sales_document_id !== $invoice->id) {
                throw $this->keyUsed('invoice');
            } elseif ($earlier->version !== $version) {
                throw $this->keyUsed('version of this invoice');
            }

            return $invoice->load(SalesDocument::SHOWN_RELATIONS);
        }, self::ATTEMPTS);
    }

    private function keyUsed(string $for): ValidationException
    {
        return ValidationException::withMessages(['idempotency_key' => "This Idempotency-Key was already used for another {$for}."]);
    }

    /**
     * @param  CorrectionInput  $input
     */
    private function correct(SalesDocument $invoice, string $key, array $input, User $user): SalesDocument
    {
        $correction = $this->prepareCorrection->handle($invoice, $input);
        if ($correction->problems !== []) {
            throw ValidationException::withMessages($correction->problems);
        }

        $this->keepOlderVersion($invoice, $key, $user);
        $corrected = $correction->after;
        SalesDocument::whileCorrecting($invoice, fn () => $this->invoiceContent->persist($corrected, $correction->rows));
        $this->issueChecks->refuseWrongAmounts($corrected->load('lines.product'));
        $this->invoiceStock->replace($corrected, $user);

        $this->queue($corrected);
        AuditLog::ofDocument('corrected', $corrected, $user, ['replaced_version' => $invoice->version]);

        return $corrected;
    }

    private function keepOlderVersion(SalesDocument $invoice, string $key, User $user): void
    {
        (new SalesDocumentCorrection)->forceFill([
            'sales_document_id' => $invoice->id,
            'user_id' => $user->id,
            'version' => $invoice->version,
            'correction_key' => $key,
            'content' => [
                'status' => $invoice->status,
                'issue_date' => $invoice->issue_date?->toDateString(),
                'due_date' => $invoice->due_date?->toDateString(),
                ...$invoice->only(self::KEPT),
                'lines' => $invoice->lines->map(fn (SalesDocumentLine $line): array => $line->only(self::KEPT_ON_LINES))->all(),
            ],
        ])->save();
    }

    /**
     * A new attempt, so that the older ones keep what LHDN said about them.
     */
    private function queue(SalesDocument $invoice): void
    {
        $invoice->forceFill([
            'status' => DocumentStatus::Queued,
            'version' => $invoice->version + 1,
            'queued_at' => now(),
            'resumed_at' => null,
        ])->save();
        (new MyInvoisSubmission)->forceFill([
            'sales_document_id' => $invoice->id,
            'status' => SubmissionStatus::Pending,
            // SubmitToMyInvois chooses the final moment when it sends the document.
            'issued_at' => now(),
        ])->save();
        SubmitInvoice::dispatchAfterCommitOf($invoice);
    }
}
