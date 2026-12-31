<?php

namespace App\Invoicing;

use App\Enums\DocumentStatus;
use App\Jobs\SubmitInvoice;
use App\Models\AuditLog;
use App\Models\Note;
use App\Models\SalesDocument;
use App\Models\SalesDocumentLine;
use App\Models\User;

/**
 * Saves a prepared credit or debit note as issued, and has it sent to LHDN. Call it in a transaction, while the invoice is locked.
 */
class NoteWriter
{
    public function __construct(private readonly DocumentNumbers $documentNumbers) {}

    /**
     * @template TNote of Note
     *
     * @param  TNote  $note  a new one
     * @return TNote
     */
    public function issue(Note $note, SalesDocument $invoice, PreparedNote $prepared, string $reason, string $key, User $user): Note
    {
        // A draft until its lines are saved, because the lines of an issued document can no longer change.
        $note->forceFill([
            ...$invoice->only(['customer_id', 'company_snapshot', 'customer_snapshot']),
            ...$prepared->totals,
            'original_document_id' => $invoice->id,
            'note_reason' => $reason,
            'issue_key' => $key,
            'created_by' => $user->id,
        ])->save();
        foreach ($prepared->rows as $row) {
            (new SalesDocumentLine)->forceFill([...$row, 'sales_document_id' => $note->id])->save();
        }

        $note->forceFill([
            'number' => $this->documentNumbers->take($note->type),
            'status' => DocumentStatus::Queued,
            'issue_date' => SalesDocument::today(),
            'queued_at' => now(),
        ])->save();
        AuditLog::ofDocument('issued', $note, $user);
        SubmitInvoice::dispatchAfterCommitOf($note);

        return $note;
    }
}
