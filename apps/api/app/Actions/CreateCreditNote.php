<?php

namespace App\Actions;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Invoicing\CreditNoteRefusedException;
use App\Invoicing\DocumentNumbers;
use App\Invoicing\PrepareCreditNote;
use App\Models\AuditLog;
use App\Models\CreditNote;
use App\Models\SalesDocument;
use App\Models\SalesDocumentLine;
use App\Models\User;
use App\Stock\InvoiceStock;
use BcMath\Number;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Issues a credit note for a valid invoice: its number, its lines and the returned stock are saved together, or nothing
 * is. The app does not send it to LHDN yet.
 *
 * @phpstan-import-type CreditLineInput from PrepareCreditNote
 */
class CreateCreditNote
{
    // MySQL cancels one of two transactions that wait for each other, and trying again is then enough.
    private const ATTEMPTS = 3;

    public function __construct(
        private readonly PrepareCreditNote $prepareCreditNote,
        private readonly DocumentNumbers $documentNumbers,
        private readonly InvoiceStock $invoiceStock,
    ) {}

    /**
     * @param  list<CreditLineInput>  $lines
     * @param  string  $key  the same key and details again return the credit note without making a second one
     *
     * @throws CreditNoteRefusedException
     * @throws ValidationException
     */
    public function handle(SalesDocument $document, string $reason, array $lines, string $key, User $user): CreditNote
    {
        try {
            return $this->createOnce($document, $reason, $lines, $key, $user);
        } catch (UniqueConstraintViolationException $exception) {
            // Another invoice took the key at the same moment. Credit notes of this one wait for each other.
            if (SalesDocument::isKeyUsed($key)) {
                throw CreditNoteRefusedException::keyUsed();
            }

            throw $exception;
        }
    }

    /**
     * @param  list<CreditLineInput>  $lines
     */
    private function createOnce(SalesDocument $document, string $reason, array $lines, string $key, User $user): CreditNote
    {
        return DB::transaction(function () use ($document, $reason, $lines, $key, $user): CreditNote {
            // Locked before anything else is read, so that of two credit notes at the same moment the second one sees the
            // first. Payments and cancelling lock the invoice too.
            $invoice = SalesDocument::query()->lockForUpdate()->findOrFail($document->id);
            $earlier = CreditNote::query()->where('issue_key', $key)->first();
            if ($earlier !== null && $this->isSame($earlier, $invoice, $reason, $lines)) {
                return $earlier->load(CreditNote::SHOWN_RELATIONS);
            }
            if (SalesDocument::isKeyUsed($key)) {
                throw CreditNoteRefusedException::keyUsed();
            }

            $invoice->refuseUnlessCreditable();

            return $this->create($invoice, $reason, $lines, $key, $user)->load(CreditNote::SHOWN_RELATIONS);
        }, self::ATTEMPTS);
    }

    /**
     * @param  list<CreditLineInput>  $lines
     */
    private function isSame(CreditNote $note, SalesDocument $invoice, string $reason, array $lines): bool
    {
        $saved = $note->load('lines.originalLine')->lines->keyBy(fn (SalesDocumentLine $line): int => (int) $line->originalLine?->position);

        return $note->original_document_id === $invoice->id
            && $note->note_reason === $reason
            && $saved->count() === count($lines)
            && array_all($lines, function (array $line) use ($saved): bool {
                $credit = $saved->get($line['line']);

                return $credit !== null
                    && $credit->goods_returned === ($line['goods_returned'] ?? null)
                    && (new Number($credit->goods_returned === null ? $credit->taxable : $credit->quantity))
                        ->compare($line['quantity'] ?? $line['amount'] ?? '0') === 0;
            });
    }

    /**
     * @param  list<CreditLineInput>  $lines
     */
    private function create(SalesDocument $invoice, string $reason, array $lines, string $key, User $user): CreditNote
    {
        $prepared = $this->prepareCreditNote->handle($invoice, $lines);

        // A draft until its lines are saved, because the lines of an issued document can no longer change.
        $note = (new CreditNote)->forceFill([
            ...$invoice->only(['customer_id', 'company_snapshot', 'customer_snapshot']),
            ...$prepared->totals,
            'original_document_id' => $invoice->id,
            'note_reason' => $reason,
            'issue_key' => $key,
            'created_by' => $user->id,
        ]);
        $note->save();
        foreach ($prepared->rows as $row) {
            (new SalesDocumentLine)->forceFill([...$row, 'sales_document_id' => $note->id])->save();
        }

        $note->forceFill([
            'number' => $this->documentNumbers->take(DocumentType::CreditNote),
            'status' => DocumentStatus::NotSent,
            'issue_date' => SalesDocument::today(),
        ])->save();
        $this->invoiceStock->returnGoods($invoice, $note, $user);
        AuditLog::ofCreditNote('issued', $note, $user);

        return $note;
    }
}
