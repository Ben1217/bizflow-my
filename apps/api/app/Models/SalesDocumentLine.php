<?php

namespace App\Models;

use App\Enums\TaxType;
use App\Tenancy\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property TaxType|null $tax_type_code
 * @property numeric-string $taxable
 * @property numeric-string $tax
 */
class SalesDocumentLine extends Model
{
    use BelongsToCompany, HasUlids;

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:4',
            'unit_price' => 'decimal:4',
            'discount' => 'decimal:2',
            'tax_type_code' => TaxType::class,
            'tax_percentage' => 'decimal:2',
            'gross' => 'decimal:2',
            'taxable' => 'decimal:2',
            'tax' => 'decimal:2',
            'total' => 'decimal:2',
        ];
    }
}
