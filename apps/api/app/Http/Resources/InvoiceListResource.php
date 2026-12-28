<?php

namespace App\Http\Resources;

use App\Enums\DocumentStatus;
use App\Enums\PaymentStatus;
use App\Models\SalesDocument;
use App\MyInvois\WaitingInvoices;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Only what the list shows, so that lines and notes are not sent for a whole page of invoices.
 *
 * @property SalesDocument $resource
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
            'needs_attention' => WaitingInvoices::attention($this->resource) !== null,
            'customer_name' => $this->customerName(),
            'issue_date' => $this->issue_date?->toDateString(),
            'due_date' => $this->due_date?->toDateString(),
            'total_payable' => $this->total_payable,
            // Only an issued invoice can be paid, and nobody has to pay a cancelled one.
            'payment_status' => $this->when(! in_array($this->status, [DocumentStatus::Draft, DocumentStatus::Cancelled], true), fn (): PaymentStatus => $this->balance()->status()),
            'updated_at' => $this->updated_at,
        ];
    }
}
