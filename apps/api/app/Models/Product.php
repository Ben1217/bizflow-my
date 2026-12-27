<?php

namespace App\Models;

use App\Tenancy\BelongsToCompany;
use App\Tenancy\CompanyBuilder;
use Database\Factories\ProductFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable([
    'sku',
    'name',
    'description',
    'unit_code',
    'unit_price',
    'default_tax_rate_id',
    'classification_code',
    'track_stock',
    'reorder_level',
])]
class Product extends Model
{
    /** @use HasFactory<ProductFactory> */
    use BelongsToCompany, HasFactory, HasUlids;

    /**
     * LHDN's classification codes: https://sdk.myinvois.hasil.gov.my/codes/classification-codes/ (read 2026-12-25)
     * Their descriptions are in apps/web/app/utils/classificationCodes.ts.
     */
    public const CLASSIFICATION_CODES = [
        '001', '002', '003', '004', '005', '006', '007', '008', '009', '010',
        '011', '012', '013', '014', '015', '016', '017', '018', '019', '020',
        '021', '022', '023', '024', '025', '026', '027', '028', '029', '030',
        '031', '032', '033', '034', '035', '036', '037', '038', '039', '040',
        '041', '042', '043', '044', '045',
    ];

    public const CONSOLIDATED = '004';

    /**
     * @return BelongsTo<TaxRate, $this>
     */
    public function defaultTaxRate(): BelongsTo
    {
        return $this->belongsTo(TaxRate::class);
    }

    /**
     * Empty until the first change of stock.
     *
     * @return HasOne<StockLevel, $this>
     */
    public function stockLevel(): HasOne
    {
        return $this->hasOne(StockLevel::class);
    }

    public function currentStock(): string
    {
        return $this->stockLevel->quantity ?? '0.0000';
    }

    /**
     * Finds products by a part of their SKU or name. An empty text finds them all.
     *
     * @param  CompanyBuilder<self>  $query
     */
    #[Scope]
    protected function matching(CompanyBuilder $query, string $search): void
    {
        // In LIKE, % and _ stand for any text, so they are escaped to search for the characters themselves.
        $escaped = addcslashes($search, '\\%_');

        if ($escaped !== '') {
            $query->whereAny(['sku', 'name'], 'like', "%{$escaped}%");
        }
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'unit_price' => 'decimal:4',
            'track_stock' => 'boolean',
            'reorder_level' => 'decimal:4',
        ];
    }
}
