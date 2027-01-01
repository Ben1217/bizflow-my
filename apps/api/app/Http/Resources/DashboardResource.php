<?php

namespace App\Http\Resources;

use App\Invoicing\Dashboard;
use App\Models\SalesDocument;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property Dashboard $resource
 *
 * @mixin Dashboard
 */
class DashboardResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $refusedNotes = $this->resource->refusedNotes();

        return [
            'owed' => $this->resource->owed(),
            'overdue' => $this->resource->overdue(),
            'months' => $this->resource->months(),
            'needs_you' => $this->resource->needsYou(),
            'refused_notes' => [
                'total' => $refusedNotes['total'],
                'latest' => $refusedNotes['latest']->map(fn (SalesDocument $note): array => $note->only(['id', 'type', 'number', 'status'])),
            ],
            'latest_invoices' => InvoiceListResource::collection($this->resource->latestInvoices()),
        ];
    }
}
