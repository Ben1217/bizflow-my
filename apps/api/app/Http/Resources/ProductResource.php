<?php

namespace App\Http\Resources;

use App\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The price and reorder level are text, because JavaScript numbers can lose decimals.
 *
 * @mixin Product
 */
class ProductResource extends JsonResource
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
            'description' => $this->description,
            'unit_code' => $this->unit_code,
            'unit_price' => $this->unit_price,
            'default_tax_rate_id' => $this->default_tax_rate_id,
            'classification_code' => $this->classification_code,
            'track_stock' => $this->track_stock,
            'reorder_level' => $this->reorder_level,
        ];
    }
}
