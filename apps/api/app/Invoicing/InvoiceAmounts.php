<?php

namespace App\Invoicing;

use BcMath\Number;

final readonly class InvoiceAmounts
{
    /**
     * @param  list<LineAmounts>  $lines
     * @param  list<TaxSubtotal>  $taxSubtotals
     */
    public function __construct(
        public array $lines,
        public array $taxSubtotals,
        public Number $totalExcludingTax,
        public Number $totalTax,
        public Number $totalIncludingTax,
        public Number $rounding,
        public Number $totalPayable,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'lines' => array_map(fn (LineAmounts $line): array => $line->toArray(), $this->lines),
            'tax_subtotals' => array_map(fn (TaxSubtotal $subtotal): array => $subtotal->toArray(), $this->taxSubtotals),
            'total_excluding_tax' => (string) $this->totalExcludingTax,
            'total_tax' => (string) $this->totalTax,
            'total_including_tax' => (string) $this->totalIncludingTax,
            'rounding' => (string) $this->rounding,
            'total_payable' => (string) $this->totalPayable,
        ];
    }
}
