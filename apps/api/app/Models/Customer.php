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

    protected $attributes = [
        'tin_status' => TinStatus::NotChecked->value,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tin_status' => TinStatus::class,
            'id_type' => IdType::class,
            'id_value' => 'encrypted',
            'is_general_public' => 'boolean',
        ];
    }
}
