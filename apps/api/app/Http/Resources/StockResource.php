<?php

namespace App\Http\Resources;

use App\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A product as the stock screen shows it.
 *
 * @mixin Product
 */
class StockResource extends JsonResource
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
            'reorder_level' => $this->reorder_level,
            'stock_level' => $this->currentStock(),
            // The first change creates the level, and only before it an opening balance is possible.
            'has_stock_history' => $this->stockLevel !== null,
        ];
    }
}
