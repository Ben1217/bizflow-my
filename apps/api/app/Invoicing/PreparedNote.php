<?php

namespace App\Invoicing;

use Illuminate\Support\Arr;

/**
 * What a credit or debit note would say. Nothing of it is saved yet.
 */
final readonly class PreparedNote
{
    // LHDN's code for "one", because an amount has no unit of its own.
    public const UNIT_OF_AN_AMOUNT = 'C62';

    // What each line takes over from the line of the invoice.
    public const COPIED = [
        'product_id', 'description', 'classification_code', 'tax_rate_id', 'tax_name', 'tax_type_code', 'tax_percentage', 'tax_exemption_reason',
    ];

    /**
     * @param  list<array<string, mixed>>  $rows  the columns of its lines
     * @param  array<string, string>  $totals  the columns of the note itself
     */
    public function __construct(public array $rows, public array $totals) {}

    /**
     * @param  list<int>  $positions  of the lines on the invoice, in the order of the request
     * @return array<string, mixed>
     */
    public function preview(array $positions): array
    {
        return [
            'lines' => array_map(
                fn (int $position, array $row): array => ['line' => $position, ...Arr::only($row, ['taxable', 'tax', 'total'])],
                Arr::sort($positions), $this->rows,
            ),
            ...$this->totals,
        ];
    }
}
