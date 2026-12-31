<?php

namespace App\Models;

use App\Enums\DocumentStatus;
use App\Enums\TaxType;
use App\Tenancy\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * @property int $position
 * @property string|null $original_line_id only on a credit or debit note, the line of the invoice that it is for
 * @property bool|null $goods_returned only when a credit note credits a quantity
 * @property TaxType|null $tax_type_code
 * @property numeric-string $quantity
 * @property numeric-string $unit_price
 * @property numeric-string $discount
 * @property numeric-string|null $tax_percentage
 * @property numeric-string $gross
 * @property numeric-string $taxable
 * @property numeric-string $tax
 */
class SalesDocumentLine extends Model
{
    use BelongsToCompany, HasUlids;

    protected static function booted(): void
    {
        $refuse = fn (SalesDocumentLine $line) => $line->refuseIfIssued();
        static::creating($refuse);
        static::updating($refuse);
        static::deleting($refuse);
    }

    private function refuseIfIssued(): void
    {
        $status = SalesDocument::statusOf($this->sales_document_id);
        $isCorrected = SalesDocument::isBeingCorrected($this->sales_document_id) && $status?->canBeCorrected() === true;

        if ($status !== null && $status !== DocumentStatus::Draft && ! $isCorrected) {
            throw new LogicException('The lines of an issued document are never changed or deleted.');
        }
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * @return BelongsTo<self, $this>
     */
    public function originalLine(): BelongsTo
    {
        return $this->belongsTo(self::class, 'original_line_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'goods_returned' => 'boolean',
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
