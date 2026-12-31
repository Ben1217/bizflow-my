<?php

namespace App\Enums;

use App\Models\CreditNote;
use App\Models\DebitNote;
use App\Models\SalesDocument;

enum DocumentType: string
{
    case Invoice = 'invoice';
    case CreditNote = 'credit_note';
    case DebitNote = 'debit_note';

    /**
     * What messages call it.
     */
    public function noun(): string
    {
        return str_replace('_', ' ', $this->value);
    }

    /**
     * Where the API and the pages keep it.
     */
    public function folder(): string
    {
        return str_replace('_', '-', $this->value).'s';
    }

    /**
     * What LHDN calls it: https://sdk.myinvois.hasil.gov.my/codes/e-invoice-types/ (read 2026-12-30)
     */
    public function lhdnCode(): string
    {
        return match ($this) {
            self::Invoice => '01',
            self::CreditNote => '02',
            self::DebitNote => '03',
        };
    }

    /**
     * @return class-string<SalesDocument>
     */
    public function model(): string
    {
        return match ($this) {
            self::Invoice => SalesDocument::class,
            self::CreditNote => CreditNote::class,
            self::DebitNote => DebitNote::class,
        };
    }
}
