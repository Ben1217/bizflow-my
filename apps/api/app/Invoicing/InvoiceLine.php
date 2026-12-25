<?php

namespace App\Invoicing;

use App\Enums\TaxType;

/**
 * What the user enters on a line. The amounts are text, because a float cannot store most of them exactly.
 */
final readonly class InvoiceLine
{
    /**
     * @param  numeric-string  $quantity
     * @param  numeric-string  $unitPrice
     * @param  numeric-string  $discount
     * @param  numeric-string  $percentage
     */
    public function __construct(
        public string $quantity,
        public string $unitPrice,
        public string $discount,
        public TaxType $taxType,
        public string $percentage,
    ) {}
}
