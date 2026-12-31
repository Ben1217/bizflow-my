<?php

namespace App\Invoicing;

use App\Enums\TaxType;
use App\Models\SalesDocument;
use App\Models\SalesDocumentLine;
use BcMath\Number;
use Illuminate\Validation\ValidationException;
use RoundingMode;

/**
 * Works out a credit note without saving anything, or refuses it with every line that goes over its limit.
 *
 * Every credit is a share of what is left, and not of the original. That way all credit notes of an invoice together are
 * never more than the invoice and its debit notes, however they are rounded, and the last one takes exactly the rest.
 *
 * @phpstan-type CreditLineInput array{line: int, quantity?: numeric-string, goods_returned?: bool, amount?: numeric-string}
 */
class PrepareCreditNote
{
    private const DECIMALS = 2;

    private const PRICE_DECIMALS = 4;

    private const ONE_PERCENT = '0.01';

    /**
     * @param  list<CreditLineInput>  $lines
     *
     * @throws ValidationException
     */
    public function handle(SalesDocument $invoice, array $lines): PreparedNote
    {
        $left = LineCredit::leftOn($invoice);
        $this->refuseOverLimit($lines, $left);

        // As on the invoice, whatever the order of the request.
        usort($lines, fn (array $one, array $other): int => $one['line'] <=> $other['line']);
        $rows = array_map(fn (array $line, int $index): array => [
            ...$this->credit($line, $left[$line['line']]),
            'position' => $index + 1,
        ], $lines, array_keys($lines));

        return $this->total($invoice, $rows);
    }

    /**
     * @param  list<CreditLineInput>  $lines
     * @param  array<int, LineCredit>  $left
     */
    private function refuseOverLimit(array $lines, array $left): void
    {
        $errors = [];
        foreach ($lines as $index => $line) {
            $limit = $left[$line['line']] ?? null;
            if ($limit === null) {
                $errors["lines.{$index}.line"] = 'This invoice has no such line.';
            } elseif (isset($line['quantity']) && $limit->quantity->compare($line['quantity']) < 0) {
                $most = PrintedNumber::quantity((string) $limit->quantity);
                $errors["lines.{$index}.quantity"] = "Line {$line['line']}: at most {$most} can still be credited.";
            } elseif (isset($line['amount']) && $limit->taxable->compare($line['amount']) < 0) {
                $most = PrintedNumber::money((string) $limit->taxable);
                $errors["lines.{$index}.amount"] = "Line {$line['line']}: at most RM {$most} before tax can still be credited.";
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * @param  CreditLineInput  $input
     * @return array<string, mixed>
     */
    private function credit(array $input, LineCredit $left): array
    {
        $line = $left->line;
        $quantity = $input['quantity'] ?? null;
        $taxable = $this->round($quantity === null
            ? new Number($input['amount'] ?? '0')
            : $left->taxable->mul($quantity)->div($left->quantity));
        $gross = $quantity === null ? $taxable : $this->round((new Number($quantity))->mul($line->unit_price));
        $price = $quantity === null ? $taxable : new Number($line->unit_price);
        if ($quantity !== null && $gross->compare($taxable) < 0) {
            // A debit note made the units dearer. Or, with a price of 3.3333, the last of three units is a sen more.
            $gross = $taxable;
            $price = $taxable->div($quantity)->round(self::PRICE_DECIMALS, RoundingMode::HalfAwayFromZero);
        }
        $tax = $this->tax($line, $taxable, $left);

        return [
            ...$line->only(PreparedNote::COPIED),
            'original_line_id' => $line->id,
            'goods_returned' => $quantity === null ? null : $input['goods_returned'] ?? false,
            'unit_code' => $quantity === null ? PreparedNote::UNIT_OF_AN_AMOUNT : $line->unit_code,
            'quantity' => $quantity ?? '1',
            'unit_price' => (string) $price,
            'discount' => (string) $gross->sub($taxable),
            'gross' => (string) $gross,
            'taxable' => (string) $taxable,
            'tax' => (string) $tax,
            'total' => (string) $taxable->add($tax),
        ];
    }

    private function tax(SalesDocumentLine $line, Number $taxable, LineCredit $left): Number
    {
        if ($taxable->compare($left->taxable) === 0) {
            return $left->tax;
        }

        $percentage = $line->tax_type_code === TaxType::Exempt ? '0' : ($line->tax_percentage ?? '0');

        return min($left->tax, $this->round($taxable->mul($percentage)->mul(self::ONE_PERCENT)));
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     *
     * @throws ValidationException
     */
    private function total(SalesDocument $invoice, array $rows): PreparedNote
    {
        $excludingTax = $this->sum(array_column($rows, 'taxable'));
        $tax = $this->sum(array_column($rows, 'tax'));
        $includingTax = $excludingTax->add($tax);

        // An invoice that was rounded to five sen has a slightly different total, and the credit notes must meet that one.
        $payableLeft = $invoice->payableLeft();
        $includingTaxLeft = (new Number($invoice->total_including_tax))
            ->add($this->sum($invoice->activeDebitNotes()->pluck('total_including_tax')->all()))
            ->sub($this->sum($invoice->activeCreditNotes()->pluck('total_including_tax')->all()));
        $payable = $includingTax->compare($includingTaxLeft) === 0 ? $payableLeft : min($includingTax, $payableLeft);

        if ($payable->compare(0) <= 0) {
            throw ValidationException::withMessages([
                'lines' => 'This credit note has no value. To add stock without a credit, change the stock of the product instead.',
            ]);
        }

        return new PreparedNote($rows, [
            'total_excluding_tax' => (string) $excludingTax,
            'total_tax' => (string) $tax,
            'total_including_tax' => (string) $includingTax,
            'rounding' => (string) $payable->sub($includingTax),
            'total_payable' => (string) $payable,
        ]);
    }

    /**
     * @param  array<numeric-string>  $amounts
     */
    private function sum(array $amounts): Number
    {
        return array_reduce($amounts, fn (Number $sum, string $amount): Number => $sum->add($amount), new Number('0.00'));
    }

    private function round(Number $amount): Number
    {
        return $amount->round(self::DECIMALS, RoundingMode::HalfAwayFromZero);
    }
}
