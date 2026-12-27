<?php

namespace App\Http\Resources;

use App\Enums\DocumentStatus;
use App\Invoicing\TaxSubtotal;
use App\Models\MyInvoisConnection;
use App\Models\SalesDocument;
use App\MyInvois\TinAdvice;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Arr;

/**
 * @mixin SalesDocument
 */
class InvoiceResource extends JsonResource
{
    // The ID number of the buyer is left out on purpose, because the page does not need it.
    private const PARTY_DETAILS = [
        'name', 'tin', 'registration_number', 'sst_number', 'phone', 'email', 'address_line_1', 'address_line_2',
        'address_line_3', 'postcode', 'city', 'state', 'country_code',
    ];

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
            'seller' => $this->when($this->company_snapshot !== null, fn (): array => $this->party($this->company_snapshot)),
            'buyer' => $this->when($this->customer_snapshot !== null, fn (): array => $this->party($this->customer_snapshot)),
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
            // Only an issued invoice can be paid and sent to LHDN.
            ...($this->status === DocumentStatus::Draft ? ['customer_tin_warning' => $this->tinWarning()] : [...$this->paymentDetails(), 'lhdn' => $this->submission()]),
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
            'payment_status' => $balance->status(),
            'amount_paid' => (string) $balance->amountPaid,
            'balance' => (string) $balance->balance,
            'payments' => PaymentResource::collection($this->payments),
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

    /**
     * @param  array<string, mixed>|null  $snapshot
     * @return array<string, mixed>
     */
    private function party(?array $snapshot): array
    {
        return Arr::only($snapshot ?? [], self::PARTY_DETAILS);
    }
}
