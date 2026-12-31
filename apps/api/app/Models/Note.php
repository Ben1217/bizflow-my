<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A credit or debit note, which changes what the buyer owes for a valid invoice without changing the invoice.
 *
 * @property string $id
 * @property string|null $number
 * @property int $version
 * @property string $original_document_id
 * @property string $note_reason
 * @property string|null $cancel_reason
 */
abstract class Note extends SalesDocument
{
    // What NoteResource shows beside the note itself.
    public const SHOWN_RELATIONS = ['invoice', 'lines.product', 'lines.originalLine', 'submissions'];

    protected $table = 'sales_documents';

    /**
     * @return BelongsTo<SalesDocument, $this>
     */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(SalesDocument::class, 'original_document_id');
    }
}
