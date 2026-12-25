<?php

namespace App\Http\Resources;

use App\Invoicing\TaxSubtotal;
use App\Models\SalesDocument;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin SalesDocument
 */
class InvoiceResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'number' => $this->number,
            'status' => $this->status,
            'version' => $this->version,
            'customer_id' => $this->customer_id,
            'customer_name' => $this->customer?->name,
            'issue_date' => $this->issue_date?->toDateString(),
            'due_date' => $this->due_date?->toDateString(),
            'payment_terms' => $this->payment_terms,
            'notes' => $this->notes,
            'round_to_five_sen' => $this->round_to_five_sen,
            'lines' => InvoiceLineResource::collection($this->lines),
            'tax_subtotals' => array_map(
                fn (TaxSubtotal $subtotal): array => $subtotal->toArray(),
                $this->taxSubtotals(),
            ),
            'total_excluding_tax' => $this->total_excluding_tax,
            'total_tax' => $this->total_tax,
            'total_including_tax' => $this->total_including_tax,
            'rounding' => $this->rounding,
            'total_payable' => $this->total_payable,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
