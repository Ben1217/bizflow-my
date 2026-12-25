<?php

namespace App\Models;

use App\Enums\TaxType;
use App\Tenancy\BelongsToCompany;
use Database\Factories\TaxRateFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * @property TaxType $tax_type_code
 * @property numeric-string $percentage
 */
#[Fillable(['name', 'tax_type_code', 'percentage', 'is_exempt', 'exemption_reason'])]
class TaxRate extends Model
{
    /** @use HasFactory<TaxRateFactory> */
    use BelongsToCompany, HasFactory, HasUlids;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tax_type_code' => TaxType::class,
            'percentage' => 'decimal:2',
            'is_exempt' => 'boolean',
        ];
    }
}
