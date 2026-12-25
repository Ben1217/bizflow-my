<?php

namespace App\Invoicing;

use BcMath\Number;

final readonly class LineAmounts
{
    public function __construct(
        public Number $gross,
        public Number $discount,
        public Number $taxable,
        public Number $tax,
        public Number $total,
    ) {}

    /**
     * @return array<string, string>
     */
    public function toArray(): array
    {
        return [
            'gross' => (string) $this->gross,
            'discount' => (string) $this->discount,
            'taxable' => (string) $this->taxable,
            'tax' => (string) $this->tax,
            'total' => (string) $this->total,
        ];
    }
}
