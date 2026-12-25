<?php

namespace App\Http\Resources;

use App\Models\SalesDocument;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Only what the list shows, so that lines and notes are not sent for a whole page of invoices.
 *
 * @mixin SalesDocument
 */
class InvoiceListResource extends JsonResource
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
            'customer_name' => $this->customer?->name,
            'issue_date' => $this->issue_date?->toDateString(),
            'due_date' => $this->due_date?->toDateString(),
            'total_payable' => $this->total_payable,
            'updated_at' => $this->updated_at,
        ];
    }
}
