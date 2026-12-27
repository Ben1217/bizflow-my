<?php

namespace App\MyInvois;

use App\Enums\IdType;
use App\Enums\TinStatus;
use App\Models\Customer;

/**
 * What the user should know about the TIN of a customer. The messages never repeat the TIN or the ID.
 *
 * LHDN checks a BRN together with the TIN since 2026-08-01, and asks for the latest BRN of the buyer. It does not say
 * that it refuses the old format, so such a BRN is sent as it is, and only a failure leads to advice:
 * https://sdk.myinvois.hasil.gov.my/sdk-1-0-release/ (read 2026-12-27)
 */
class TinAdvice
{
    private const CURRENT_BRN = '/^\d{12}$/D';

    /**
     * What is wrong, or null when nothing is known to be wrong.
     */
    public static function problem(Customer $customer): ?string
    {
        if ($customer->is_general_public || blank($customer->tin)) {
            return null;
        }

        $generalTin = GeneralTin::tryFrom($customer->tin);
        if ($generalTin !== null) {
            return self::misuse($generalTin, $customer);
        }

        return $customer->tin_status === TinStatus::Invalid
            ? 'LHDN could not find this TIN together with this ID, or considers them invalid. Check both with the customer.'.self::aboutBrn($customer)
            : null;
    }

    /**
     * What to think about before an invoice is issued. A TIN that does not match stops it anyway.
     */
    public static function warningBeforeIssuing(Customer $customer): ?string
    {
        if ($customer->is_general_public || blank($customer->tin)) {
            return null;
        }

        return match (true) {
            GeneralTin::tryFrom($customer->tin) !== null => self::problem($customer),
            $customer->tin_status === TinStatus::NotChecked => 'The TIN of this customer was not checked with LHDN. If it is wrong, LHDN will not accept the invoice.',
            default => null,
        };
    }

    public static function aboutFormat(Customer $customer): string
    {
        return 'The TIN or the ID is written in a way that LHDN does not accept. Check both with the customer.'.self::aboutBrn($customer);
    }

    private static function misuse(GeneralTin $generalTin, Customer $customer): ?string
    {
        if ($customer->id_type === null || blank($customer->id_value)
            || $generalTin->isFor($customer->id_type, $customer->id_value, $customer->country_code)) {
            return null;
        }

        return "This General TIN is only for {$generalTin->purpose()}. LHDN may reject an invoice with it.";
    }

    private static function aboutBrn(Customer $customer): string
    {
        // A company in another country has no BRN from Malaysia.
        if ($customer->id_type !== IdType::BusinessRegistration || ! in_array($customer->country_code, [null, MalaysianState::COUNTRY], true)) {
            return '';
        }

        $format = preg_match(self::CURRENT_BRN, (string) $customer->id_value) === 1 ? '' : ' This BRN is not in the 12-digit format.';

        return "{$format} Ask the customer for the latest BRN that is registered with LHDN.";
    }
}
