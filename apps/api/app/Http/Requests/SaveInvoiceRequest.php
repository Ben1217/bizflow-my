<?php

namespace App\Http\Requests;

use App\Invoicing\DraftInvoices;
use App\Models\Customer;
use App\Models\Product;
use App\Models\TaxRate;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\Attributes\FailOnUnknownFields;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;

/**
 * Used to create and to replace a draft, so every field must be sent, even when it is empty. What a draft may lack is
 * only required when it is issued. Lengths match the sales_documents and sales_document_lines tables.
 *
 * @phpstan-import-type InvoiceInput from DraftInvoices
 */
#[FailOnUnknownFields]
class SaveInvoiceRequest extends FormRequest
{
    private const MOST_LINES = 100;

    // Amounts must arrive as text, because a JSON number may already have lost decimals.
    private const QUANTITY_OR_PRICE = ['string', 'numeric', 'decimal:0,4', 'max:99999999999.9999'];

    private const DISCOUNT = ['string', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999999999.99'];

    private const CALCULATED = [
        'tax_subtotals', 'total_excluding_tax', 'total_tax', 'total_including_tax', 'rounding', 'total_payable',
    ];

    private const CALCULATED_ON_LINES = ['gross', 'taxable', 'tax', 'total'];

    /**
     * The server always works out these amounts itself, so what the browser previewed is dropped.
     */
    protected function prepareForValidation(): void
    {
        $input = Arr::except($this->input(), self::CALCULATED);

        if (is_array($input['lines'] ?? null)) {
            $input['lines'] = array_map(
                fn (mixed $line): mixed => is_array($line) ? Arr::except($line, self::CALCULATED_ON_LINES) : $line,
                $input['lines'],
            );
        }

        $this->replace($input);
    }

    /**
     * @return array<string, list<string|ValidationRule|\Stringable>>
     */
    public function rules(): array
    {
        $version = $this->route('invoice') === null ? [] : ['version' => ['required', 'integer', 'min:1']];

        return [
            ...$version,
            'customer_id' => ['bail', 'present', 'nullable', 'string', $this->own(Customer::class, [$this->input('customer_id')])],
            'due_date' => ['bail', 'present', 'nullable', 'string', 'date_format:Y-m-d'],
            'payment_terms' => ['present', 'nullable', 'string', 'max:300'],
            'notes' => ['present', 'nullable', 'string', 'max:2000'],
            'round_to_five_sen' => ['required', 'boolean'],
            'lines' => ['bail', 'present', 'array', 'list', 'max:'.self::MOST_LINES],
            'lines.*' => ['array'],
            'lines.*.product_id' => ['bail', 'present', 'nullable', 'string', $this->own(Product::class, $this->ofLines('product_id'))],
            'lines.*.description' => ['present', 'nullable', 'string', 'max:300'],
            'lines.*.classification_code' => ['bail', 'present', 'nullable', 'string', Rule::in(Product::CLASSIFICATION_CODES)],
            'lines.*.unit_code' => ['bail', 'present', 'nullable', 'string', 'regex:/^[A-Z0-9]{2,3}$/D'],
            'lines.*.quantity' => ['bail', 'required', ...self::QUANTITY_OR_PRICE, 'gt:0'],
            'lines.*.unit_price' => ['bail', 'required', ...self::QUANTITY_OR_PRICE, 'min:0'],
            'lines.*.discount' => ['bail', 'required', ...self::DISCOUNT],
            'lines.*.tax_rate_id' => ['bail', 'present', 'nullable', 'string', $this->own(TaxRate::class, $this->ofLines('tax_rate_id'))],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'lines.*.unit_code.regex' => 'The unit code must be two or three capital letters or digits, for example KGM.',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'customer_id' => 'customer',
            'round_to_five_sen' => 'five-sen rounding',
            'lines.*' => 'line',
            'lines.*.product_id' => 'product',
            'lines.*.description' => 'description',
            'lines.*.classification_code' => 'classification',
            'lines.*.unit_code' => 'unit code',
            'lines.*.quantity' => 'quantity',
            'lines.*.unit_price' => 'unit price',
            'lines.*.discount' => 'discount',
            'lines.*.tax_rate_id' => 'tax rate',
        ];
    }

    /**
     * What the user entered, without the version.
     *
     * @return InvoiceInput
     */
    public function invoice(): array
    {
        /** @var InvoiceInput $input the rules above guarantee this shape */
        $input = Arr::except($this->validated(), 'version');

        return [...$input, 'round_to_five_sen' => $this->boolean('round_to_five_sen')];
    }

    /**
     * Accepts only IDs of the current company. One query for all lines, where an "exists" rule needs one for each.
     *
     * @param  class-string<Customer|Product|TaxRate>  $model
     * @param  array<mixed>  $ids
     */
    private function own(string $model, array $ids): \Stringable
    {
        $sent = array_slice(array_unique(array_filter($ids, is_string(...))), 0, self::MOST_LINES);

        return Rule::in($sent === [] ? [] : $model::query()->whereKey($sent)->pluck('id')->all());
    }

    /**
     * @return array<mixed>
     */
    private function ofLines(string $field): array
    {
        $lines = $this->input('lines');

        return is_array($lines) ? array_column(array_filter($lines, is_array(...)), $field) : [];
    }
}
