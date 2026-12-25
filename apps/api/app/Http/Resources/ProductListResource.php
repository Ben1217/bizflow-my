<?php

namespace App\Http\Resources;

use App\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What the list shows, and what an invoice line copies when this product is picked.
 *
 * @mixin Product
 */
class ProductListResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'sku' => $this->sku,
            'name' => $this->name,
            'unit_code' => $this->unit_code,
            'unit_price' => $this->unit_price,
            'default_tax_rate_id' => $this->default_tax_rate_id,
            'default_tax_rate' => $this->defaultTaxRate?->name,
            'classification_code' => $this->classification_code,
            'track_stock' => $this->track_stock,
        ];
    }
}
