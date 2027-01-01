<?php

namespace App\Http\Resources;

use App\Invoicing\CancelOutcome;
use App\Invoicing\TaxSubtotal;
use App\Models\MyInvoisConnection;
use App\Models\Note;
use App\Models\SalesDocumentLine;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What a credit and a debit note have in common.
 *
 * @mixin Note
 */
abstract class NoteResource extends JsonResource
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
                ...$this->kindOfLine($line),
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
            'cancel_requested_at' => $this->cancel_requested_at,
            'cancel_outcome' => CancelOutcome::of($this->resource),
            'cancellable_until' => $this->cancellableUntil(),
            'is_too_late_to_cancel' => $this->isTooLateToCancel(),
            'lhdn' => new SubmissionResource($this->resource, MyInvoisConnection::query()->exists()),
        ];
    }

    /**
     * What only one kind of note says about a line.
     *
     * @return array<string, mixed>
     */
    protected function kindOfLine(SalesDocumentLine $line): array
    {
        return [];
    }
}
