<?php

namespace App\Models;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Invoicing\TaxSubtotal;
use App\Tenancy\BelongsToCompany;
use App\Tenancy\CompanyBuilder;
use BcMath\Number;
use Database\Factories\SalesDocumentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * An invoice. Only DraftInvoices may write drafts, because it works out the amounts.
 *
 * @property DocumentStatus $status
 * @property Carbon|null $issue_date
 * @property Carbon|null $due_date
 */
#[Fillable(['customer_id', 'due_date', 'payment_terms', 'notes', 'round_to_five_sen'])]
class SalesDocument extends Model
{
    /** @use HasFactory<SalesDocumentFactory> */
    use BelongsToCompany, HasFactory, HasUlids;

    // What InvoiceResource shows beside the document itself.
    public const SHOWN_RELATIONS = ['customer', 'lines.product'];

    protected $attributes = [
        'type' => DocumentType::Invoice->value,
        'status' => DocumentStatus::Draft->value,
        'version' => 1,
    ];

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * @return HasMany<SalesDocumentLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(SalesDocumentLine::class)->orderBy('position');
    }

    /**
     * Added up from the saved lines, in the order of LHDN's codes. Lines without a tax rate are left out.
     *
     * @return list<TaxSubtotal>
     */
    public function taxSubtotals(): array
    {
        $subtotals = [];
        foreach ($this->lines as $line) {
            if ($line->tax_type_code === null) {
                continue;
            }
            $code = $line->tax_type_code->value;
            $soFar = $subtotals[$code] ?? null;
            $subtotals[$code] = new TaxSubtotal(
                $line->tax_type_code,
                (new Number($line->taxable))->add($soFar->taxable ?? 0),
                (new Number($line->tax))->add($soFar->tax ?? 0),
            );
        }

        // As text, or PHP would compare "01" and "E" as different kinds of values.
        ksort($subtotals, SORT_STRING);

        return array_values($subtotals);
    }

    /**
     * Finds invoices by a part of their number or of the customer's name. An empty text finds them all.
     *
     * @param  CompanyBuilder<self>  $query
     */
    #[Scope]
    protected function matching(CompanyBuilder $query, string $search): void
    {
        if ($search === '') {
            return;
        }

        // In LIKE, % and _ stand for any text, so they are escaped to search for the characters themselves.
        $pattern = '%'.addcslashes($search, '\\%_').'%';

        $query->where(fn (Builder $either) => $either
            ->where('number', 'like', $pattern)
            ->orWhereHas('customer', fn (Builder $customer) => $customer->where('name', 'like', $pattern)));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => DocumentType::class,
            'status' => DocumentStatus::class,
            'issue_date' => 'date',
            'due_date' => 'date',
            'round_to_five_sen' => 'boolean',
            'total_excluding_tax' => 'decimal:2',
            'total_tax' => 'decimal:2',
            'total_including_tax' => 'decimal:2',
            'rounding' => 'decimal:2',
            'total_payable' => 'decimal:2',
            'version' => 'integer',
        ];
    }
}
