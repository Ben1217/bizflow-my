<?php

namespace App\Enums;

/**
 * LHDN's buyer ID types and their lengths:
 * https://sdk.myinvois.hasil.gov.my/documents/invoice-v1-1/ (read 2026-12-25)
 */
enum IdType: string
{
    case BusinessRegistration = 'BRN';
    case Nric = 'NRIC';
    case Passport = 'PASSPORT';
    case Army = 'ARMY';

    public const LONGEST = 20;

    public function maxLength(): int
    {
        return match ($this) {
            self::BusinessRegistration => self::LONGEST,
            self::Nric, self::Passport, self::Army => 12,
        };
    }
}
