<?php

namespace App\Http\Resources;

use App\Invoicing\TaxSubtotal;
use App\Models\CreditNote;
use App\Models\SalesDocumentLine;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin CreditNote
 */
class CreditNoteResource extends JsonResource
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
            'reason' => $this->note_reason,
            'issue_date' => $this->issue_date?->toDateString(),
            'invoice' => $this->invoice?->only(['id', 'number', 'status']),
            'customer_name' => $this->customerName(),
            'seller' => PartyDetails::of($this->company_snapshot),
            'buyer' => PartyDetails::of($this->customer_snapshot),
            'lines' => $this->lines->map(fn (SalesDocumentLine $line): array => [
                'original_line' => $line->originalLine?->position,
                'credits' => $line->goods_returned === null ? 'amount' : 'quantity',
                'goods_returned' => $line->goods_returned,
                ...(new InvoiceLineResource($line))->toArray($request),
            ])->all(),
            'tax_subtotals' => array_map(fn (TaxSubtotal $subtotal): array => $subtotal->toArray(), $this->taxSubtotals()),
            'total_excluding_tax' => $this->total_excluding_tax,
            'total_tax' => $this->total_tax,
            'total_including_tax' => $this->total_including_tax,
            'rounding' => $this->rounding,
            'total_payable' => $this->total_payable,
            'cancelled_at' => $this->cancelled_at,
            'cancel_reason' => $this->cancel_reason,
        ];
    }
}
