<?php

namespace App\Invoicing;

use App\Enums\DocumentStatus;
use App\Models\CreditNote;
use App\Models\DebitNote;
use App\Models\Note;
use App\Models\SalesDocument;
use App\MyInvois\CannotCancelException;
use App\Stock\InvoiceStock;

/**
 * What must be true before an issued document may be cancelled, here or at LHDN. Call it on a locked one, see lockAgain().
 */
class CancellationGuard
{
    public function __construct(private readonly InvoiceStock $invoiceStock) {}

    /**
     * @throws CannotCancelException
     * @throws NoteRefusedException
     */
    public function refuseUnlessPossible(SalesDocument $document): void
    {
        if ($document->status === DocumentStatus::Draft) {
            throw CannotCancelException::draft();
        }
        if (! $document->status->canBeCancelled()) {
            throw CannotCancelException::withLhdn($document->type);
        }

        match (true) {
            // Nobody owes anything for a cancelled invoice, and it holds no goods, so its notes no longer limit each other.
            $document instanceof Note && $document->invoice?->status === DocumentStatus::Cancelled => null,
            $document instanceof CreditNote => $this->invoiceStock->refuseIfGoodsAreGone($document),
            $document instanceof DebitNote => $this->refuseIfCreditNotesNeed($document),
            default => $this->refuseIfPaidOrNoted($document),
        };
    }

    private function refuseIfPaidOrNoted(SalesDocument $invoice): void
    {
        if ($invoice->payments()->whereNull('voided_at')->exists()) {
            throw CannotCancelException::hasPayments();
        }
        [$credits, $debits] = [$invoice->activeCreditNotes()->pluck('number'), $invoice->activeDebitNotes()->pluck('number')];
        if ($credits->isNotEmpty() || $debits->isNotEmpty()) {
            throw CannotCancelException::hasNotes($credits->all(), $debits->all());
        }
    }

    private function refuseIfCreditNotesNeed(DebitNote $note): void
    {
        /** @var SalesDocument $invoice the database makes sure that there is one */
        $invoice = $note->invoice;
        $invoice->refuseWhileDebitNoteIsUnclear(except: $note);
        $this->refuseIfPartOfAPrice($invoice, $note);
        $this->refuseIfCreditedTooMuch($invoice, $note);
    }

    /**
     * A credit of a quantity takes its share of every debit note before it, and that share would stay credited.
     */
    private function refuseIfPartOfAPrice(SalesDocument $invoice, DebitNote $note): void
    {
        $debitedLines = $note->lines->pluck('original_line_id');
        $credits = $invoice->activeCreditNotes()->filter(
            // The IDs are in the order of issuing, because the invoice was locked each time.
            fn (CreditNote $credit): bool => $credit->id > $note->id
                && $credit->lines->whereNotNull('goods_returned')->whereIn('original_line_id', $debitedLines)->isNotEmpty(),
        );
        if ($credits->isNotEmpty()) {
            throw NoteRefusedException::partOfAPrice($credits->pluck('number')->all());
        }
    }

    /**
     * Looks at what would be left without the note.
     */
    private function refuseIfCreditedTooMuch(SalesDocument $invoice, DebitNote $note): void
    {
        $without = (clone $invoice)->setRelation('debitNotes', $invoice->debitNotes->except([$note->id]));
        $overLines = collect(LineCredit::leftOn($without))
            ->filter(fn (LineCredit $left): bool => $left->isBelowZero())
            ->map(fn (LineCredit $left): string => $left->line->id);
        if ($overLines->isEmpty() && $without->payableLeft()->compare(0) >= 0) {
            return;
        }

        // When only the rounding of the whole invoice is in the way, any credit note can make room.
        $credits = $invoice->activeCreditNotes()->filter(
            fn (CreditNote $credit): bool => $overLines->isEmpty() || $credit->lines->whereIn('original_line_id', $overLines)->isNotEmpty(),
        );

        throw NoteRefusedException::alreadyCredited($credits->pluck('number')->all());
    }
}
