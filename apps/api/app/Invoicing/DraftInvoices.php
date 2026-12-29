<?php

namespace App\Invoicing;

use App\Models\SalesDocument;
use App\Models\SalesDocumentLine;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Creates, replaces, copies and deletes drafts. The input is what SaveInvoiceRequest accepted.
 *
 * @phpstan-import-type InvoiceInput from InvoiceContent
 */
class DraftInvoices
{
    // MySQL cancels one of two transactions that wait for each other, and trying again is then enough.
    private const ATTEMPTS = 3;

    private const ENTERED_ON_LINES = [
        'product_id', 'description', 'classification_code', 'unit_code', 'quantity', 'unit_price', 'discount', 'tax_rate_id',
    ];

    public function __construct(private readonly InvoiceContent $invoiceContent) {}

    /**
     * @param  InvoiceInput  $input
     */
    public function create(array $input, User $user): SalesDocument
    {
        return DB::transaction(
            fn (): SalesDocument => $this->invoiceContent->save((new SalesDocument)->forceFill(['created_by' => $user->id]), $input),
            self::ATTEMPTS,
        );
    }

    /**
     * @param  InvoiceInput  $input
     *
     * @throws DraftConflictException
     */
    public function update(SalesDocument $document, int $version, array $input): SalesDocument
    {
        return DB::transaction(function () use ($document, $version, $input): SalesDocument {
            $draft = $this->lockDraft($document, $version);

            return $this->invoiceContent->save($draft->forceFill(['version' => $version + 1]), $input);
        }, self::ATTEMPTS);
    }

    /**
     * @throws DraftConflictException
     */
    public function delete(SalesDocument $document, int $version): void
    {
        // The database deletes the lines together with the draft.
        DB::transaction(fn () => $this->lockDraft($document, $version)->delete(), self::ATTEMPTS);
    }

    /**
     * Makes a new draft of any invoice, also of an issued one. The amounts follow the tax rates as they are now.
     */
    public function duplicate(SalesDocument $document, User $user): SalesDocument
    {
        return DB::transaction(function () use ($document, $user): SalesDocument {
            // Read again in here, so that a save at the same moment cannot mix old and new lines in the copy.
            $original = SalesDocument::query()->with('lines')->findOrFail($document->id);
            $today = SalesDocument::today();

            return $this->invoiceContent->save(
                (new SalesDocument)->forceFill(['created_by' => $user->id, 'issue_date' => $today]),
                [...$this->inputOf($original), 'due_date' => $original->due_date === null ? null : $today],
            );
        }, self::ATTEMPTS);
    }

    /**
     * What the user entered to get this document.
     *
     * @return InvoiceInput
     */
    private function inputOf(SalesDocument $document): array
    {
        /** @var InvoiceInput $input the columns were saved from this shape */
        $input = [
            ...$document->only(['customer_id', 'payment_terms', 'notes', 'round_to_five_sen']),
            'due_date' => $document->due_date?->toDateString(),
            'lines' => $document->lines->map(fn (SalesDocumentLine $line): array => $line->only(self::ENTERED_ON_LINES))->all(),
        ];

        return $input;
    }

    /**
     * Locked, so that of two saves with the same version the second one sees the new version and is refused.
     */
    private function lockDraft(SalesDocument $document, int $version): SalesDocument
    {
        $draft = SalesDocument::query()->lockForUpdate()->findOrFail($document->id);
        $draft->refuseUnlessDraft($version);

        return $draft;
    }
}
