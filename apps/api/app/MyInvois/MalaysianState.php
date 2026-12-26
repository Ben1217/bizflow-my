<?php

namespace App\MyInvois;

/**
 * LHDN wants the code of a Malaysian state, and users mostly type its name:
 * https://sdk.myinvois.hasil.gov.my/codes/state-codes/ (read 2026-12-26)
 *
 * Its code 17, "Not Applicable", is missing here, because LHDN refuses it for an address in Malaysia.
 */
class MalaysianState
{
    public const COUNTRY = 'MYS';

    private const CODES_BY_NAME = [
        'johor' => '01',
        'kedah' => '02',
        'kelantan' => '03',
        'melaka' => '04',
        'malacca' => '04',
        'negeri sembilan' => '05',
        'pahang' => '06',
        'pulau pinang' => '07',
        'penang' => '07',
        'perak' => '08',
        'perlis' => '09',
        'selangor' => '10',
        'terengganu' => '11',
        'sabah' => '12',
        'sarawak' => '13',
        'kuala lumpur' => '14',
        'labuan' => '15',
        'putrajaya' => '16',
    ];

    private const FEDERAL_TERRITORY = '/^(wilayah persekutuan|w\.? ?p\.?) /';

    public static function codeOf(string $state): ?string
    {
        if (self::isCode($state)) {
            return $state;
        }

        $name = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $state)));

        return self::CODES_BY_NAME[preg_replace(self::FEDERAL_TERRITORY, '', $name)] ?? null;
    }

    public static function isCode(string $state): bool
    {
        return in_array($state, self::CODES_BY_NAME, true);
    }
}
