<?php

namespace App\Enums;

/**
 * LHDN's tax type codes: https://sdk.myinvois.hasil.gov.my/codes/tax-types/ (read 2026-12-25)
 */
enum TaxType: string
{
    case SalesTax = '01';
    case ServiceTax = '02';
    case TourismTax = '03';
    case HighValueGoodsTax = '04';
    case LowValueGoodsSalesTax = '05';
    case NotApplicable = '06';
    case Exempt = 'E';

    /**
     * The same names as in apps/web/app/utils/taxTypes.ts.
     */
    public function label(): string
    {
        return match ($this) {
            self::SalesTax => 'Sales Tax',
            self::ServiceTax => 'Service Tax',
            self::TourismTax => 'Tourism Tax',
            self::HighValueGoodsTax => 'High-Value Goods Tax',
            self::LowValueGoodsSalesTax => 'Sales Tax on Low Value Goods',
            self::NotApplicable => 'Not Applicable',
            self::Exempt => 'Tax exemption',
        };
    }
}
