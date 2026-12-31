<?php

namespace App\Http\Resources;

use App\Enums\SubmissionStatus;
use App\Models\SalesDocument;
use App\MyInvois\ValidationLink;
use App\MyInvois\WaitingInvoices;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * How far an issued invoice, credit note or debit note got with LHDN. There is no submission before the first attempt.
 *
 * @property SalesDocument $resource
 */
class SubmissionResource extends JsonResource
{
    public function __construct(SalesDocument $invoice, private readonly bool $isConnected)
    {
        parent::__construct($invoice);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $submission = $this->resource->submissions->first();

        return [
            'is_connected' => $this->isConnected,
            'uuid' => $submission?->document_uuid,
            'submitted_at' => $submission?->status === SubmissionStatus::Accepted ? $submission->answered_at : null,
            'validated_at' => $submission?->validated_at,
            'validation_link' => ValidationLink::of($this->resource),
            'errors' => $submission->errors ?? [],
            'problem' => $submission?->problem,
            'retry_at' => $submission?->retry_at,
            'attention' => WaitingInvoices::attention($this->resource),
        ];
    }
}
