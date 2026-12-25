<?php

namespace App\Actions;

use App\Enums\TaxType;
use App\Invoicing\InvoiceAmounts;
use App\Invoicing\InvoiceLine;
use App\Invoicing\LineAmounts;
use App\Invoicing\TaxSubtotal;
use BcMath\Number;
use RoundingMode;

/**
 * Works out every amount on an invoice. The browser shows a preview with the same rules, see
 * apps/web/app/utils/calculateInvoice.ts. Both must pass the cases in fixtures/money-vectors.json.
 *
 * Every step is rounded to two decimals, so the printed amounts add up by hand.
 *
 * The totals follow LHDN: one subtotal for each tax type, also when its rates differ, and five-sen rounding as a
 * separate amount after the total including tax:
 * https://sdk.myinvois.hasil.gov.my/mathematical-mappings/ (read 2026-12-25)
 */
class CalculateInvoice
{
    private const DECIMALS = 2;

    private const ONE_PERCENT = '0.01';

    private const FIVE_SEN = '0.05';

    private const FIVE_SEN_IN_ONE_RINGGIT = 20;

    /**
     * @param  list<InvoiceLine>  $lines
     */
    public function handle(array $lines, bool $roundToFiveSen): InvoiceAmounts
    {
        $lineAmounts = array_map($this->line(...), $lines);
        $totalExcludingTax = $this->sum(array_column($lineAmounts, 'taxable'));
        $totalTax = $this->sum(array_column($lineAmounts, 'tax'));
        $totalIncludingTax = $totalExcludingTax->add($totalTax);
        $totalPayable = $roundToFiveSen ? $this->toFiveSen($totalIncludingTax) : $totalIncludingTax;

        return new InvoiceAmounts(
            lines: $lineAmounts,
            taxSubtotals: $this->taxSubtotals($lines, $lineAmounts),
            totalExcludingTax: $totalExcludingTax,
            totalTax: $totalTax,
            totalIncludingTax: $totalIncludingTax,
            rounding: $totalPayable->sub($totalIncludingTax),
            totalPayable: $totalPayable,
        );
    }

    private function line(InvoiceLine $line): LineAmounts
    {
        $gross = $this->round((new Number($line->quantity))->mul($line->unitPrice));
        $discount = $this->round(new Number($line->discount));
        $taxable = $gross->sub($discount);
        $percentage = $line->taxType === TaxType::Exempt ? '0' : ($line->percentage ?? '0');
        $tax = $this->round($taxable->mul($percentage)->mul(self::ONE_PERCENT));

        return new LineAmounts($gross, $discount, $taxable, $tax, $taxable->add($tax));
    }

    /**
     * @param  list<InvoiceLine>  $lines
     * @param  list<LineAmounts>  $lineAmounts  in the same order as the lines
     * @return list<TaxSubtotal>
     */
    private function taxSubtotals(array $lines, array $lineAmounts): array
    {
        $subtotals = [];
        foreach (TaxType::cases() as $taxType) {
            $amounts = array_filter(
                $lineAmounts,
                fn (int $index): bool => $lines[$index]->taxType === $taxType,
                ARRAY_FILTER_USE_KEY,
            );
            if ($amounts !== []) {
                $subtotals[] = new TaxSubtotal(
                    $taxType,
                    $this->sum(array_column($amounts, 'taxable')),
                    $this->sum(array_column($amounts, 'tax')),
                );
            }
        }

        return $subtotals;
    }

    /**
     * @param  array<Number>  $amounts
     */
    private function sum(array $amounts): Number
    {
        return array_reduce(
            $amounts,
            fn (Number $sum, Number $amount): Number => $sum->add($amount),
            $this->round(new Number(0)),
        );
    }

    private function toFiveSen(Number $amount): Number
    {
        return $amount->mul(self::FIVE_SEN_IN_ONE_RINGGIT)
            ->round(0, RoundingMode::HalfAwayFromZero)
            ->mul(self::FIVE_SEN);
    }

    private function round(Number $amount): Number
    {
        return $amount->round(self::DECIMALS, RoundingMode::HalfAwayFromZero);
    }
}
