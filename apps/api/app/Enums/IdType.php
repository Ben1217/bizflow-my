<?php

namespace App\Enums;

/**
 * LHDN's ID types of a seller or a buyer, and their lengths:
 * https://sdk.myinvois.hasil.gov.my/documents/invoice-v1-1/ (read 2026-12-25)
 */
enum IdType: string
{
    case BusinessRegistration = 'BRN';
    case Nric = 'NRIC';
    case Passport = 'PASSPORT';
    case Army = 'ARMY';

    public const LONGEST = 20;

    /**
     * The number of a person is private, so pages and PDFs leave it out.
     */
    public function isPersonal(): bool
    {
        return $this !== self::BusinessRegistration;
    }

    /**
     * @param  array<string, mixed>  $company  with an enum from the company itself, text from an invoice, or no type from an older invoice
     */
    public static function ofSeller(array $company): self
    {
        $type = $company['registration_type'] ?? self::BusinessRegistration;

        return $type instanceof self ? $type : self::from($type);
    }

    public function maxLength(): int
    {
        return match ($this) {
            self::BusinessRegistration => self::LONGEST,
            self::Nric, self::Passport, self::Army => 12,
        };
    }
}
