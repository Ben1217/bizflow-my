<?php

namespace App\Invoicing;

use App\Enums\TaxType;
use BcMath\Number;

final readonly class TaxSubtotal
{
    public function __construct(
        public TaxType $taxType,
        public Number $taxable,
        public Number $tax,
    ) {}

    /**
     * @return array<string, string>
     */
    public function toArray(): array
    {
        return [
            'tax_type_code' => $this->taxType->value,
            'taxable' => (string) $this->taxable,
            'tax' => (string) $this->tax,
        ];
    }
}
