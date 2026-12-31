<?php

namespace App\Invoicing;

use App\Actions\CalculateInvoice;
use App\Models\SalesDocument;
use App\Models\SalesDocumentLine;
use Illuminate\Validation\ValidationException;

/**
 * Works out a debit note without saving anything. It has no upper limit but what the database can save.
 *
 * @phpstan-type DebitLineInput array{line: int, amount: numeric-string}
 */
class PrepareDebitNote
{
    // The largest amount that the columns can hold.
    private const LARGEST_TOTAL = '9999999999999.99';

    public function __construct(private readonly CalculateInvoice $calculateInvoice) {}

    /**
     * @param  list<DebitLineInput>  $lines
     *
     * @throws ValidationException
     */
    public function handle(SalesDocument $invoice, array $lines): PreparedNote
    {
        $originals = $this->originals($invoice, $lines);

        // As on the invoice, whatever the order of the request.
        usort($lines, fn (array $one, array $other): int => $one['line'] <=> $other['line']);
        $amounts = $this->calculateInvoice->handle(array_map(fn (array $line): InvoiceLine => new InvoiceLine(
            quantity: '1',
            unitPrice: $line['amount'],
            discount: '0',
            taxType: $originals[$line['line']]->tax_type_code,
            percentage: $originals[$line['line']]->tax_percentage,
        ), $lines), roundToFiveSen: false);
        if ($amounts->totalPayable->compare(self::LARGEST_TOTAL) > 0) {
            throw ValidationException::withMessages(['lines' => 'The total of this debit note is too large.']);
        }

        return new PreparedNote(
            array_map(fn (array $line, LineAmounts $amount, int $index): array => [
                ...$originals[$line['line']]->only(PreparedNote::COPIED),
                ...$amount->toArray(),
                'original_line_id' => $originals[$line['line']]->id,
                'position' => $index + 1,
                'unit_code' => PreparedNote::UNIT_OF_AN_AMOUNT,
                'quantity' => '1',
                'unit_price' => (string) $amount->taxable,
            ], $lines, $amounts->lines, array_keys($lines)),
            [
                'total_excluding_tax' => (string) $amounts->totalExcludingTax,
                'total_tax' => (string) $amounts->totalTax,
                'total_including_tax' => (string) $amounts->totalIncludingTax,
                'rounding' => (string) $amounts->rounding,
                'total_payable' => (string) $amounts->totalPayable,
            ],
        );
    }

    /**
     * @param  list<DebitLineInput>  $lines
     * @return array<int, SalesDocumentLine> by their position on the invoice
     */
    private function originals(SalesDocument $invoice, array $lines): array
    {
        $originals = $invoice->lines->keyBy('position')->all();
        $errors = [];
        foreach ($lines as $index => $line) {
            if (! isset($originals[$line['line']])) {
                $errors["lines.{$index}.line"] = 'This invoice has no such line.';
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $originals;
    }
}
