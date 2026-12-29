<?php

namespace App\Invoicing;

use App\Enums\TaxType;
use App\Models\SalesDocumentLine;
use App\Models\TaxRate;

/**
 * The tax of a line, copied from its rate. A later change of the rate does not reach it.
 */
final readonly class LineTax
{
    /**
     * @param  numeric-string  $percentage
     */
    private function __construct(
        public string $rateId,
        public string $name,
        public TaxType $taxType,
        public string $percentage,
        public ?string $exemptionReason,
    ) {}

    public static function ofRate(?TaxRate $rate): ?self
    {
        return $rate === null ? null : new self($rate->id, $rate->name, $rate->tax_type_code, $rate->percentage, $rate->exemption_reason);
    }

    public static function ofLine(SalesDocumentLine $line): ?self
    {
        return $line->tax_type_code === null ? null : new self(
            (string) $line->tax_rate_id, (string) $line->tax_name, $line->tax_type_code, $line->tax_percentage ?? '0', $line->tax_exemption_reason,
        );
    }

    /**
     * @return array{name: string, tax_type_code: string, percentage: numeric-string, exemption_reason: ?string}
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'tax_type_code' => $this->taxType->value,
            'percentage' => $this->percentage,
            'exemption_reason' => $this->exemptionReason,
        ];
    }
}
