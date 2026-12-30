<?php

namespace App\Invoicing;

use App\Models\SalesDocument;
use App\Models\SalesDocumentLine;
use BcMath\Number;

/**
 * What can still be credited on a line of an invoice, after every credit note that is not cancelled.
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
        $invoice->loadMissing(['lines', 'creditNotes.lines']);
        $credited = $invoice->activeCreditNotes()->flatMap(fn (SalesDocument $note) => $note->lines)->groupBy('original_line_id');

        $left = [];
        foreach ($invoice->lines as $line) {
            [$quantity, $taxable, $tax] = [new Number($line->quantity), new Number($line->taxable), new Number($line->tax)];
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
