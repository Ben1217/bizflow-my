<?php

namespace App\MyInvois;

use App\Enums\IdType;

/**
 * The TINs that LHDN gives to everybody without an own one, from appendix 1 of its e-Invoice Specific Guideline 4.10:
 * https://www.hasil.gov.my/wp-content/uploads/IRBM-e-Invoice-Specific-Guideline.pdf (read 2026-12-27)
 *
 * Which IDs go with them is also in https://sdk.myinvois.hasil.gov.my/documentvalidationrules/taxpayer-validator-error/
 */
enum GeneralTin: string
{
    case GeneralPublic = 'EI00000000010';
    case ForeignBuyer = 'EI00000000020';
    case ForeignSupplier = 'EI00000000030';
    case Government = 'EI00000000040';

    private const NOT_APPLICABLE = 'NA';

    /**
     * Whether it is for a buyer with this ID. The ID must be complete.
     */
    public function isFor(IdType $idType, string $idValue, ?string $country): bool
    {
        return match ($this) {
            self::GeneralPublic => in_array($idType, [IdType::Nric, IdType::Army], true),
            self::ForeignBuyer => $idType === IdType::Passport
                || ($idType === IdType::BusinessRegistration && $country !== MalaysianState::COUNTRY),
            self::ForeignSupplier => false,
            self::Government => $idType === IdType::BusinessRegistration && $idValue === self::NOT_APPLICABLE,
        };
    }

    public function purpose(): string
    {
        return match ($this) {
            self::GeneralPublic => 'individuals who only give a MyKad or MyTentera number',
            self::ForeignBuyer => 'foreign buyers, who give a passport number or a registration number from another country',
            self::ForeignSupplier => 'foreign suppliers, and never for a customer',
            self::Government => 'the government, authorities and exempt institutions without a TIN, with the ID type BRN and the ID value NA',
        };
    }
}
