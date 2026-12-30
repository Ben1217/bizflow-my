<?php

namespace App\Models;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Lowers what the buyer owes for a valid invoice, without changing the invoice. Only CreateCreditNote may add them, and
 * only CancelCreditNote may cancel them.
 *
 * @property string $original_document_id
 * @property string $note_reason
 */
#[Hidden(['company_snapshot', 'customer_snapshot'])]
class CreditNote extends SalesDocument
{
    // What CreditNoteResource shows beside the note itself.
    public const SHOWN_RELATIONS = ['invoice', 'lines.product', 'lines.originalLine'];

    protected const TYPE = DocumentType::CreditNote;

    protected $table = 'sales_documents';

    protected $attributes = [
        'type' => DocumentType::CreditNote->value,
        'status' => DocumentStatus::Draft->value,
        'version' => 1,
    ];

    /**
     * @return BelongsTo<SalesDocument, $this>
     */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(SalesDocument::class, 'original_document_id');
    }
}
