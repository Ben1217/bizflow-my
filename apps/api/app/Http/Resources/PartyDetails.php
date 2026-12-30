<?php

namespace App\Http\Resources;

use App\Enums\IdType;
use Illuminate\Support\Arr;

/**
 * The company or the customer as they were when a document was issued.
 */
final class PartyDetails
{
    // The ID number of a person is left out on purpose, because the page does not need it.
    private const SHOWN = [
        'name', 'tin', 'registration_number', 'sst_number', 'phone', 'email', 'address_line_1', 'address_line_2',
        'address_line_3', 'postcode', 'city', 'state', 'country_code',
    ];

    /**
     * @param  array<string, mixed>|null  $snapshot
     * @return array<string, mixed>
     */
    public static function of(?array $snapshot): array
    {
        $details = Arr::only($snapshot ?? [], self::SHOWN);

        return IdType::ofSeller($snapshot ?? [])->isPersonal() ? Arr::except($details, 'registration_number') : $details;
    }
}
