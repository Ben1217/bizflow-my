<?php

namespace App\Invoicing;

use App\Models\Company;
use App\Models\SalesDocument;

/**
 * What an invoice would say after a correction. Nothing of it is saved yet.
 */
final readonly class PreparedCorrection
{
    /**
     * @param  SalesDocument  $before  with its saved lines
     * @param  SalesDocument  $after  its customer and lines are not saved
     * @param  Company  $seller  the details that the invoice will have
     * @param  list<array<string, mixed>>  $rows  the lines, for InvoiceContent
     * @param  list<int|null>  $savedLines  for each line, the position it had before, or null for a new line
     * @param  list<int>  $keptTaxes  the indexes of the lines that keep their saved tax
     * @param  array<string, string>  $problems  what stops the correction, by field, without the stock
     */
    public function __construct(
        public SalesDocument $before,
        public SalesDocument $after,
        public Company $seller,
        public array $rows,
        public array $savedLines,
        public array $keptTaxes,
        public array $problems,
    ) {}
}
