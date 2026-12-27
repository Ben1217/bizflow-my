<?php

namespace App\Models;

use App\Enums\IdType;
use App\Enums\TinStatus;
use App\Tenancy\BelongsToCompany;
use Database\Factories\CustomerFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property IdType|null $id_type
 * @property TinStatus $tin_status
 * @property Carbon|null $tin_checked_at when LHDN gave this status
 */
// The TIN status is left out on purpose, because only the check with LHDN may change it.
#[Fillable([
    'name',
    'tin',
    'id_type',
    'id_value',
    'sst_number',
    'phone',
    'email',
    'address_line_1',
    'address_line_2',
    'address_line_3',
    'postcode',
    'city',
    'state',
    'country_code',
    'is_general_public',
])]
#[Hidden(['id_value'])]
class Customer extends Model
{
    /** @use HasFactory<CustomerFactory> */
    use BelongsToCompany, HasFactory, HasUlids;

    // What LHDN checks together. A new value makes the last result worthless.
    public const TIN_DETAILS = ['tin', 'id_type', 'id_value'];

    protected $attributes = [
        'tin_status' => TinStatus::NotChecked->value,
    ];

    protected static function booted(): void
    {
        static::updating(function (Customer $customer): void {
            // Not isDirty(), because encrypting the same ID again can count as a change.
            $before = array_map($customer->getOriginal(...), self::TIN_DETAILS);
            if ($before !== array_values($customer->only(self::TIN_DETAILS))) {
                $customer->forceFill(['tin_status' => TinStatus::NotChecked, 'tin_checked_at' => null]);
            }
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tin_status' => TinStatus::class,
            'tin_checked_at' => 'datetime',
            'id_type' => IdType::class,
            'id_value' => 'encrypted',
            'is_general_public' => 'boolean',
        ];
    }
}
