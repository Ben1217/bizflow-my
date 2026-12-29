<?php

namespace App\Invoicing;

use App\Actions\CalculateInvoice;
use App\Models\SalesDocument;
use App\Models\SalesDocumentLine;
use App\Models\TaxRate;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

/**
 * Works out the amounts of an invoice and saves them together with its lines. The input is what SaveInvoiceRequest
 * accepted. Call it in a transaction, or the invoice could be saved without its lines.
 *
 * @phpstan-type LineInput array{product_id: ?string, description: ?string, classification_code: ?string,
 *     unit_code: ?string, quantity: numeric-string, unit_price: numeric-string, discount: numeric-string,
 *     tax_rate_id: ?string}
 * @phpstan-type InvoiceInput array{customer_id: ?string, due_date: ?string, payment_terms: ?string, notes: ?string,
 *     round_to_five_sen: bool, lines: list<LineInput>}
 */
class InvoiceContent
{
    // The largest amount that fits the columns.
    private const LARGEST_AMOUNT = '9999999999999.99';

    public function __construct(private readonly CalculateInvoice $calculateInvoice) {}

    /**
     * @param  InvoiceInput  $input
     *
     * @throws ValidationException
     */
    public function save(SalesDocument $invoice, array $input): SalesDocument
    {
        $taxRates = TaxRate::query()->findMany(array_filter(array_column($input['lines'], 'tax_rate_id')))->keyBy('id');
        $taxes = array_map(fn (array $line): ?LineTax => LineTax::ofRate($taxRates->get($line['tax_rate_id'])), $input['lines']);
        $this->persist($invoice, $this->fill($invoice, $input, $taxes));

        return $invoice->load(SalesDocument::SHOWN_RELATIONS);
    }

    /**
     * Writes the input and the totals on the invoice, without saving anything.
     *
     * @param  InvoiceInput  $input
     * @param  list<LineTax|null>  $taxes  the tax of each line, in the same order
     * @return list<array<string, mixed>> the lines, for persist()
     *
     * @throws ValidationException
     */
    public function fill(SalesDocument $invoice, array $input, array $taxes): array
    {
        $amounts = $this->calculate($input, $taxes);
        $this->refuseImpossibleAmounts($amounts);

        $invoice->fill(Arr::except($input, 'lines'))->forceFill([
            'total_excluding_tax' => (string) $amounts->totalExcludingTax,
            'total_tax' => (string) $amounts->totalTax,
            'total_including_tax' => (string) $amounts->totalIncludingTax,
            'rounding' => (string) $amounts->rounding,
            'total_payable' => (string) $amounts->totalPayable,
        ]);

        return $this->rows($input['lines'], $amounts, $taxes);
    }

    /**
     * @param  list<array<string, mixed>>  $rows  what fill() returned
     */
    public function persist(SalesDocument $invoice, array $rows): void
    {
        $invoice->save();
        // A new invoice only has its ID now.
        $owner = ['company_id' => $invoice->company_id, 'sales_document_id' => $invoice->id];
        $this->saveLines($invoice, array_map(fn (array $row): array => [...$row, ...$owner], $rows));
    }

    /**
     * @param  InvoiceInput  $input
     * @param  list<LineTax|null>  $taxes
     */
    private function calculate(array $input, array $taxes): InvoiceAmounts
    {
        $lines = array_map(fn (array $line, ?LineTax $tax): InvoiceLine => new InvoiceLine(
            quantity: $line['quantity'],
            unitPrice: $line['unit_price'],
            discount: $line['discount'],
            taxType: $tax?->taxType,
            percentage: $tax?->percentage,
        ), $input['lines'], $taxes);

        return $this->calculateInvoice->handle($lines, $input['round_to_five_sen']);
    }

    /**
     * @throws ValidationException
     */
    private function refuseImpossibleAmounts(InvoiceAmounts $amounts): void
    {
        $errors = [];
        foreach ($amounts->lines as $index => $line) {
            if ($line->gross > self::LARGEST_AMOUNT || $line->total > self::LARGEST_AMOUNT) {
                $errors["lines.{$index}.quantity"] = 'The amount of this line is too large.';
            } elseif ($line->discount > $line->gross) {
                $errors["lines.{$index}.discount"] = "The discount cannot be more than the line amount of RM {$line->gross}.";
            }
        }
        if ($errors === [] && ($amounts->totalIncludingTax > self::LARGEST_AMOUNT || $amounts->totalPayable > self::LARGEST_AMOUNT)) {
            $errors['lines'] = 'The total of this invoice is too large.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * @param  list<LineInput>  $lines
     * @param  list<LineTax|null>  $taxes
     * @return list<array<string, mixed>>
     */
    private function rows(array $lines, InvoiceAmounts $amounts, array $taxes): array
    {
        return array_map(fn (array $line, ?LineTax $tax, int $index): array => [
            ...$line,
            ...$amounts->lines[$index]->toArray(),
            'position' => $index + 1,
            'tax_rate_id' => $tax?->rateId,
            'tax_name' => $tax?->name,
            'tax_type_code' => $tax?->taxType,
            'tax_percentage' => $tax?->percentage,
            'tax_exemption_reason' => $tax?->exemptionReason,
        ], $lines, $taxes, array_keys($lines));
    }

    /**
     * Reuses the saved lines instead of deleting them all, so an autosave only writes the lines that changed.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    private function saveLines(SalesDocument $invoice, array $rows): void
    {
        $saved = $invoice->lines()->get();

        foreach ($saved->take(count($rows)) as $index => $line) {
            $line->forceFill($rows[$index])->save();
        }

        SalesDocumentLine::query()->whereKey($saved->skip(count($rows))->modelKeys())->delete();
        SalesDocumentLine::query()->fillAndInsert(array_slice($rows, $saved->count()));
    }
}
