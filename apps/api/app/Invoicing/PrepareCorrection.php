<?php

namespace App\Invoicing;

use App\Actions\IssueInvoice;
use App\Models\Company;
use App\Models\Customer;
use App\Models\SalesDocument;
use App\Models\SalesDocumentLine;
use App\Models\TaxRate;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

/**
 * Works out what an invoice says after a correction, and what is wrong with it. It saves nothing, so that the preview
 * and the correction itself share it. The input is what PreviewCorrectionRequest accepted.
 *
 * @phpstan-import-type LineInput from InvoiceContent
 *
 * @phpstan-type CorrectedLine array{product_id: ?string, description: ?string, classification_code: ?string,
 *     unit_code: ?string, quantity: numeric-string, unit_price: numeric-string, discount: numeric-string,
 *     tax_rate_id: ?string, saved_line: ?int, keeps_saved_tax: bool}
 * @phpstan-type CorrectionInput array{customer_id: ?string, due_date: ?string, payment_terms: ?string, notes: ?string,
 *     round_to_five_sen: bool, customer_details: string, company_details: string, lines: list<CorrectedLine>}
 */
class PrepareCorrection
{
    // Whether the invoice keeps the details it was issued with, or gets the ones of today.
    public const SAVED = 'saved';

    public const CURRENT = 'current';

    public function __construct(
        private readonly InvoiceContent $invoiceContent,
        private readonly IssueChecks $issueChecks,
    ) {}

    /**
     * @param  CorrectionInput  $input
     *
     * @throws ValidationException when the amounts cannot be worked out
     */
    public function handle(SalesDocument $invoice, array $input): PreparedCorrection
    {
        $invoice->load(['lines.product', 'payments']);
        $savedLines = $invoice->lines->keyBy('position');
        $this->refuseUnknownLines($savedLines, $input['lines']);

        $after = clone $invoice;
        $rows = $this->invoiceContent->fill($after, [
            'customer_id' => $input['customer_id'],
            'due_date' => $input['due_date'],
            'payment_terms' => $input['payment_terms'],
            'notes' => $input['notes'],
            'round_to_five_sen' => $input['round_to_five_sen'],
            'lines' => array_map($this->withoutChoices(...), $input['lines']),
        ], $this->taxes($savedLines, $input['lines']));
        $after->setRelation('lines', $this->unsavedLines($rows));
        $this->setCustomer($invoice, $after, $input);
        $seller = $this->seller($invoice, $input['company_details']);
        if ($input['company_details'] === self::CURRENT) {
            $after->forceFill(['company_snapshot' => $seller->only(IssueInvoice::COMPANY_DETAILS)]);
        }

        return new PreparedCorrection(
            before: $invoice,
            after: $after,
            seller: $seller,
            rows: $rows,
            savedLines: array_column($input['lines'], 'saved_line'),
            keptTaxes: array_keys(array_filter($input['lines'], fn (array $line): bool => $line['keeps_saved_tax'])),
            problems: $this->problems($after, $seller),
        );
    }

    /**
     * @param  Collection<int|string, SalesDocumentLine>  $saved  by position
     * @param  list<CorrectedLine>  $lines
     */
    private function refuseUnknownLines(Collection $saved, array $lines): void
    {
        $unknown = array_filter($lines, fn (array $line): bool => $line['saved_line'] !== null && ! $saved->has($line['saved_line']));

        if ($unknown !== []) {
            throw ValidationException::withMessages(Arr::mapWithKeys(
                $unknown, fn (array $line, int $index): array => ["lines.{$index}.saved_line" => 'The invoice does not have this line.'],
            ));
        }
    }

    /**
     * @param  CorrectedLine  $line
     * @return LineInput
     */
    private function withoutChoices(array $line): array
    {
        unset($line['saved_line'], $line['keeps_saved_tax']);

        return $line;
    }

    /**
     * Today's rate counts only when the user chose it.
     *
     * @param  Collection<int|string, SalesDocumentLine>  $saved  by position
     * @param  list<CorrectedLine>  $lines
     * @return list<LineTax|null>
     */
    private function taxes(Collection $saved, array $lines): array
    {
        $rates = TaxRate::query()->findMany(array_filter(array_column($lines, 'tax_rate_id')))->keyBy('id');

        return array_map(function (array $line) use ($saved, $rates): ?LineTax {
            $savedLine = $line['keeps_saved_tax'] ? $saved->get($line['saved_line']) : null;

            return $savedLine === null ? LineTax::ofRate($rates->get($line['tax_rate_id'])) : LineTax::ofLine($savedLine);
        }, $lines);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return Collection<int, SalesDocumentLine>
     */
    private function unsavedLines(array $rows): Collection
    {
        $lines = new Collection(array_map(fn (array $row): SalesDocumentLine => (new SalesDocumentLine)->forceFill($row), $rows));

        return $lines->load('product');
    }

    /**
     * Another customer always brings the details of today, because the saved ones are of the old customer.
     *
     * @param  CorrectionInput  $input
     */
    private function setCustomer(SalesDocument $before, SalesDocument $after, array $input): void
    {
        $customer = $input['customer_id'] === null ? null : Customer::query()->find($input['customer_id']);

        if ($customer !== null && $customer->id === $before->customer_id && $input['customer_details'] === self::SAVED) {
            $customer = $this->asSaved($customer, $before->customer_snapshot ?? []);
        } else {
            $after->forceFill(['customer_snapshot' => $customer?->only(IssueInvoice::CUSTOMER_DETAILS)]);
        }
        $after->setRelation('customer', $customer);
    }

    /**
     * The customer as it was, for the checks. What LHDN said about the TIN of today only counts for the same TIN and ID.
     *
     * @param  array<string, mixed>  $details
     */
    private function asSaved(Customer $customer, array $details): Customer
    {
        $saved = (new Customer)->forceFill($details);
        $isSameTin = $saved->only(Customer::TIN_DETAILS) === $customer->only(Customer::TIN_DETAILS);

        return $isSameTin ? $saved->forceFill(['tin_status' => $customer->tin_status]) : $saved;
    }

    private function seller(SalesDocument $invoice, string $choice): Company
    {
        return $choice === self::SAVED
            ? (new Company)->forceFill($invoice->company_snapshot ?? [])
            : Company::query()->findOrFail($invoice->company_id);
    }

    /**
     * @return array<string, string>
     */
    private function problems(SalesDocument $after, Company $seller): array
    {
        $problems = [
            ...$this->issueChecks->incomplete($after, $seller, (string) $after->issue_date?->toDateString()),
            ...$this->belowPayments($after),
        ];

        // An incomplete invoice cannot be written as a document.
        return $problems === [] ? $this->issueChecks->tooLarge($after) : $problems;
    }

    /**
     * @return array<string, string>
     */
    private function belowPayments(SalesDocument $after): array
    {
        $balance = $after->balance();

        return $balance->refundDue->compare(0) === 0 || $after->lines->isEmpty()
            ? []
            : ['lines' => "RM {$balance->amountPaid} is already paid, so the total cannot be less. Void a payment first, or change the lines."];
    }
}
