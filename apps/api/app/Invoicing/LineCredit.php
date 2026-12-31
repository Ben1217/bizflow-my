<?php

namespace App\Invoicing;

use App\Models\Note;
use App\Models\SalesDocument;
use App\Models\SalesDocumentLine;
use BcMath\Number;
use Illuminate\Support\Collection;

/**
 * What can still be credited on a line of an invoice: what it says and what debit notes added, less every credit note.
 * Cancelled notes do not count.
 */
final readonly class LineCredit
{
    private function __construct(
        public SalesDocumentLine $line,
        public Number $quantity,
        public Number $taxable,
        public Number $tax,
    ) {}

    /**
     * Call it on a locked invoice before saving a credit note, or another one could take the same amounts.
     *
     * @return array<int, self> by the position of the line
     */
    public static function leftOn(SalesDocument $invoice): array
    {
        $invoice->loadMissing(['lines', 'creditNotes.lines', 'debitNotes.lines']);
        $byOriginal = fn (Collection $notes): Collection => $notes->flatMap(fn (Note $note) => $note->lines)->groupBy('original_line_id');
        $credited = $byOriginal($invoice->activeCreditNotes());
        $debited = $byOriginal($invoice->activeDebitNotes());

        $left = [];
        foreach ($invoice->lines as $line) {
            [$quantity, $taxable, $tax] = [new Number($line->quantity), new Number($line->taxable), new Number($line->tax)];
            foreach ($debited->get($line->id, []) as $debit) {
                // A debited amount makes the goods dearer, but not more.
                $taxable = $taxable->add($debit->taxable);
                $tax = $tax->add($debit->tax);
            }
            foreach ($credited->get($line->id, []) as $credit) {
                // A credited amount makes the goods cheaper, but not fewer.
                $quantity = $credit->goods_returned === null ? $quantity : $quantity->sub($credit->quantity);
                $taxable = $taxable->sub($credit->taxable);
                $tax = $tax->sub($credit->tax);
            }
            $left[$line->position] = new self($line, $quantity, $taxable, $tax);
        }

        return $left;
    }

    /**
     * Whether more is credited than there is, which only cancelling a debit note could cause.
     */
    public function isBelowZero(): bool
    {
        return $this->taxable->compare(0) < 0 || $this->tax->compare(0) < 0;
    }

    /**
     * @return array<string, int|string>
     */
    public function toArray(): array
    {
        return [
            'line' => $this->line->position,
            'quantity' => (string) $this->quantity,
            'taxable' => (string) $this->taxable,
            'tax' => (string) $this->tax,
        ];
    }
}
