<?php

namespace App\MyInvois;

/**
 * LHDN refuses spaces, brackets and dashes, which users may type:
 * https://sdk.myinvois.hasil.gov.my/documentvalidationrules/core-fields-validator-error/ (read 2026-12-26)
 */
class PhoneNumber
{
    private const VALID = '/^\+?[0-9]{8,20}$/D';

    private const LONGEST = 20;

    private const MALAYSIA = '+60';

    public static function format(string $phone, ?string $countryCode): string
    {
        $number = (string) preg_replace('/[^0-9+]/', '', $phone);

        // Inside Malaysia a number starts with 0, which is left out after the country code.
        return $countryCode === MalaysianState::COUNTRY && str_starts_with($number, '0')
            ? self::MALAYSIA.substr($number, 1)
            : $number;
    }

    public static function isValid(string $phone, ?string $countryCode): bool
    {
        $number = self::format($phone, $countryCode);

        return strlen($number) <= self::LONGEST && preg_match(self::VALID, $number) === 1;
    }
}
