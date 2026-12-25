<?php

namespace App\Http\Resources;

use App\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Only what the list shows, with the name of the tax rate instead of its ID.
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
            'default_tax_rate' => $this->defaultTaxRate?->name,
            'track_stock' => $this->track_stock,
        ];
    }
}
