<?php

namespace App\Invoicing;

use App\Actions\CalculateInvoice;
use App\Models\Company;
use App\Models\MyInvoisConnection;
use App\Models\SalesDocument;
use App\MyInvois\InvoiceDocument;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * What an invoice must pass before it goes to LHDN.
 */
class IssueChecks
{
    public function __construct(
        private readonly MissingInvoiceDetails $missingInvoiceDetails,
        private readonly CalculateInvoice $calculateInvoice,
        private readonly InvoiceDocument $invoiceDocument,
    ) {}

    /**
     * @param  string  $issueDate  as YYYY-MM-DD
     *
     * @throws ValidationException
     */
    public function refuseIncomplete(SalesDocument $invoice, Company $company, string $issueDate): void
    {
        $this->refuseIfAny($this->incomplete($invoice, $company, $issueDate));
    }

    /**
     * Only an issued invoice can be written as a document, so this comes last. The exception undoes everything.
     *
     * @throws ValidationException
     */
    public function refuseIfTooLarge(SalesDocument $invoice): void
    {
        $this->refuseIfAny($this->tooLarge($invoice));
    }

    /**
     * @param  string  $issueDate  as YYYY-MM-DD
     * @return array<string, string> a message for the user by field
     */
    public function incomplete(SalesDocument $invoice, Company $company, string $issueDate): array
    {
        return [
            ...$this->missingConnection(),
            ...$this->missingInvoiceDetails->handle($invoice, $company, $issueDate),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function tooLarge(SalesDocument $invoice): array
    {
        return InvoiceDocument::isTooLarge($this->invoiceDocument->toJson($invoice, now()))
            ? ['lines' => 'This invoice is larger than the 300 KB that LHDN accepts. Shorten its texts, or split it into several invoices.']
            : [];
    }

    /**
     * The user confirmed the saved amounts, so they are checked and not replaced.
     */
    public function refuseWrongAmounts(SalesDocument $invoice): void
    {
        $lines = [];
        $saved = [];
        foreach ($invoice->lines as $line) {
            $lines[] = new InvoiceLine(
                quantity: $line->quantity,
                unitPrice: $line->unit_price,
                discount: $line->discount,
                taxType: $line->tax_type_code,
                percentage: $line->tax_percentage,
            );
            $saved[] = $line->only(['gross', 'discount', 'taxable', 'tax', 'total']);
        }
        $amounts = $this->calculateInvoice->handle($lines, $invoice->round_to_five_sen);

        $isSame = $saved === array_map(fn (LineAmounts $line): array => $line->toArray(), $amounts->lines)
            && $invoice->total_excluding_tax === (string) $amounts->totalExcludingTax
            && $invoice->total_tax === (string) $amounts->totalTax
            && $invoice->total_including_tax === (string) $amounts->totalIncludingTax
            && $invoice->rounding === (string) $amounts->rounding
            && $invoice->total_payable === (string) $amounts->totalPayable;

        if (! $isSame) {
            throw new LogicException("The saved amounts of invoice {$invoice->id} do not match its lines.");
        }
    }

    /**
     * @return array<string, string>
     */
    private function missingConnection(): array
    {
        return MyInvoisConnection::query()->exists() ? [] : ['connection' => 'Connect your company to MyInvois first.'];
    }

    /**
     * @param  array<string, string>  $messages
     */
    private function refuseIfAny(array $messages): void
    {
        if ($messages !== []) {
            throw ValidationException::withMessages($messages);
        }
    }
}
