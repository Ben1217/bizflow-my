<?php

namespace App\Models;

use App\Actions\CopyDefaultTaxRates;
use Database\Factories\CompanyFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

#[Fillable([
    'name',
    'tin',
    'registration_number',
    'sst_number',
    'msic_code',
    'address_line_1',
    'address_line_2',
    'address_line_3',
    'postcode',
    'city',
    'state',
    'country_code',
    'phone',
    'email',
    'allow_negative_stock',
])]
class Company extends Model
{
    /** @use HasFactory<CompanyFactory> */
    use HasFactory, HasUlids;

    // The same as in the table, so a company that was just created has it too.
    protected $attributes = ['allow_negative_stock' => false];

    protected static function booted(): void
    {
        // Create companies inside a transaction, so that none is left behind with only some of its tax rates.
        static::created(fn (Company $company) => app(CopyDefaultTaxRates::class)->handle($company));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['allow_negative_stock' => 'boolean'];
    }
}
