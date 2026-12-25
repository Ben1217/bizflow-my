<?php

namespace App\Http\Resources;

use App\Models\SalesDocumentLine;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Has no ID, because a save reuses the lines by their position, so an ID would not follow a line that moves.
 *
 * @mixin SalesDocumentLine
 */
class InvoiceLineResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'product_sku' => $this->product?->sku,
            ...$this->only([
                'product_id', 'description', 'classification_code', 'unit_code', 'quantity', 'unit_price', 'discount',
                'tax_rate_id', 'tax_name', 'tax_type_code', 'tax_percentage', 'tax_exemption_reason',
                'gross', 'taxable', 'tax', 'total',
            ]),
        ];
    }
}
