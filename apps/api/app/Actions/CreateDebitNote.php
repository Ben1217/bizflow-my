<?php

namespace App\Actions;

use App\Enums\DocumentType;
use App\Invoicing\NoteRefusedException;
use App\Invoicing\NoteWriter;
use App\Invoicing\PrepareDebitNote;
use App\Models\DebitNote;
use App\Models\SalesDocument;
use App\Models\SalesDocumentLine;
use App\Models\User;
use BcMath\Number;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Issues a debit note for a valid invoice: its number and its lines are saved together, or nothing is. The stock stays as
 * it is. Then the app sends it to LHDN.
 *
 * @phpstan-import-type DebitLineInput from PrepareDebitNote
 */
class CreateDebitNote
{
    // MySQL cancels one of two transactions that wait for each other, and trying again is then enough.
    private const ATTEMPTS = 3;

    public function __construct(
        private readonly PrepareDebitNote $prepareDebitNote,
        private readonly NoteWriter $noteWriter,
    ) {}

    /**
     * @param  list<DebitLineInput>  $lines
     * @param  string  $key  the same key and details again return the debit note without making a second one
     *
     * @throws NoteRefusedException
     * @throws ValidationException
     */
    public function handle(SalesDocument $document, string $reason, array $lines, string $key, User $user): DebitNote
    {
        try {
            return $this->createOnce($document, $reason, $lines, $key, $user);
        } catch (UniqueConstraintViolationException $exception) {
            // Another invoice took the key at the same moment. Notes of this one wait for each other.
            if (SalesDocument::isKeyUsed($key)) {
                throw NoteRefusedException::keyUsed();
            }

            throw $exception;
        }
    }

    /**
     * @param  list<DebitLineInput>  $lines
     */
    private function createOnce(SalesDocument $document, string $reason, array $lines, string $key, User $user): DebitNote
    {
        return DB::transaction(function () use ($document, $reason, $lines, $key, $user): DebitNote {
            // Locked before anything else is read, as for payments, credit notes and cancelling.
            $invoice = SalesDocument::query()->lockForUpdate()->findOrFail($document->id);
            $earlier = DebitNote::query()->where('issue_key', $key)->first();
            if ($earlier !== null && $this->isSame($earlier, $invoice, $reason, $lines)) {
                return $earlier->load(DebitNote::SHOWN_RELATIONS);
            }
            if (SalesDocument::isKeyUsed($key)) {
                throw NoteRefusedException::keyUsed();
            }

            $invoice->refuseUnlessNotesAllowed(DocumentType::DebitNote);
            $prepared = $this->prepareDebitNote->handle($invoice, $lines);

            return $this->noteWriter->issue(new DebitNote, $invoice, $prepared, $reason, $key, $user)->load(DebitNote::SHOWN_RELATIONS);
        }, self::ATTEMPTS);
    }

    /**
     * @param  list<DebitLineInput>  $lines
     */
    private function isSame(DebitNote $note, SalesDocument $invoice, string $reason, array $lines): bool
    {
        $saved = $note->load('lines.originalLine')->lines->keyBy(fn (SalesDocumentLine $line): int => (int) $line->originalLine?->position);

        return $note->original_document_id === $invoice->id
            && $note->note_reason === $reason
            && $saved->count() === count($lines)
            && array_all($lines, function (array $line) use ($saved): bool {
                $debit = $saved->get($line['line']);

                return $debit !== null && (new Number($debit->taxable))->compare($line['amount']) === 0;
            });
    }
}
