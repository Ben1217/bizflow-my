<?php

namespace App\Http\Resources;

use App\Enums\DocumentStatus;
use App\Enums\PaymentStatus;
use App\Invoicing\CancelOutcome;
use App\Invoicing\InvoiceTimeline;
use App\Invoicing\LineCredit;
use App\Invoicing\TaxSubtotal;
use App\Models\MyInvoisConnection;
use App\Models\Note;
use App\Models\SalesDocument;
use App\MyInvois\TinAdvice;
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
            'customer_name' => $this->customerName(),
            // Only an issued invoice has these, as the company and the customer were when it was issued.
            'seller' => $this->when($this->company_snapshot !== null, fn (): array => PartyDetails::of($this->company_snapshot)),
            'buyer' => $this->when($this->customer_snapshot !== null, fn (): array => PartyDetails::of($this->customer_snapshot)),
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
            // Only an issued invoice can be paid, sent to LHDN and cancelled.
            ...($this->status === DocumentStatus::Draft ? ['customer_tin_warning' => $this->tinWarning()] : [
                ...$this->paymentDetails(),
                ...$this->noteDetails(),
                'lhdn' => $this->submission(),
                'cancellation' => $this->cancellation(),
                'cancel_outcome' => CancelOutcome::of($this->resource),
                'timeline' => InvoiceTimeline::of($this->resource),
            ]),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function paymentDetails(): array
    {
        $balance = $this->balance();

        return [
            // Nobody has to pay a cancelled invoice.
            'payment_status' => $this->when($this->status !== DocumentStatus::Cancelled, fn (): PaymentStatus => $balance->status()),
            'amount_paid' => (string) $balance->amountPaid,
            'amount_credited' => (string) $balance->amountCredited,
            'amount_debited' => (string) $balance->amountDebited,
            'balance' => (string) $balance->balance,
            'refund_due' => (string) $balance->refundDue,
            'payments' => PaymentResource::collection($this->payments),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function noteDetails(): array
    {
        $listed = fn (Note $note): array => [
            ...$note->only(['id', 'number', 'status']),
            'issue_date' => $note->issue_date?->toDateString(),
            'total_payable' => $note->total_payable,
        ];

        return [
            'credit_notes' => $this->creditNotes->map($listed)->all(),
            'debit_notes' => $this->debitNotes->map($listed)->all(),
            // What the lines still allow, and empty when the invoice cannot have a credit note now.
            'credit_left' => $this->resource->canHaveNotes()
                ? array_map(fn (LineCredit $left): array => $left->toArray(), array_values(LineCredit::leftOn($this->resource)))
                : [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function cancellation(): array
    {
        return [
            'until' => $this->cancellableUntil(),
            'is_too_late' => $this->isTooLateToCancel(),
            'requested_at' => $this->cancel_requested_at,
            'cancelled_at' => $this->cancelled_at,
            'reason' => $this->cancel_reason,
        ];
    }

    private function tinWarning(): ?string
    {
        return $this->customer === null ? null : TinAdvice::warningBeforeIssuing($this->customer);
    }

    private function submission(): SubmissionResource
    {
        return new SubmissionResource($this->resource, MyInvoisConnection::query()->exists());
    }
}
