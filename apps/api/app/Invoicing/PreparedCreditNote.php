<?php

namespace App\Invoicing;

/**
 * What a credit note would say. Nothing of it is saved yet.
 */
final readonly class PreparedCreditNote
{
    /**
     * @param  list<array<string, mixed>>  $rows  the columns of its lines
     * @param  array<string, string>  $totals  the columns of the note itself
     */
    public function __construct(public array $rows, public array $totals) {}
}
