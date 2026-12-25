<?php

namespace App\Http\Requests;

use App\Models\Product;
use App\Tenancy\CurrentCompany;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\Attributes\FailOnUnknownFields;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Used to create and to replace a product, so every field must be sent, even when it is empty.
 * Lengths match the products table.
 */
#[FailOnUnknownFields]
class SaveProductRequest extends FormRequest
{
    // Amounts must arrive as text, because a JSON number may already have lost decimals.
    private const AMOUNT = ['string', 'numeric', 'decimal:0,4', 'min:0', 'max:99999999999.9999'];

    /**
     * @return array<string, list<string|ValidationRule|\Stringable>>
     */
    public function rules(CurrentCompany $currentCompany): array
    {
        // These two rules query the table directly, so they do not know the current company by themselves.
        $companyId = $currentCompany->get()->id;
        $uniqueSku = Rule::unique('products', 'sku')->where('company_id', $companyId)->ignore($this->route('product'));
        $ownTaxRate = Rule::exists('tax_rates', 'id')->where('company_id', $companyId);

        return [
            'sku' => ['bail', 'required', 'string', 'max:50', $uniqueSku],
            'name' => ['required', 'string', 'max:300'],
            'description' => ['present', 'nullable', 'string', 'max:300'],
            'unit_code' => ['bail', 'required', 'string', 'regex:/^[A-Z0-9]{2,3}$/D'],
            'unit_price' => ['bail', 'required', ...self::AMOUNT],
            'default_tax_rate_id' => ['bail', 'required', 'string', $ownTaxRate],
            'classification_code' => ['bail', 'required', 'string', Rule::in(Product::CLASSIFICATION_CODES)],
            'track_stock' => ['required', 'boolean'],
            'reorder_level' => ['bail', 'present', 'nullable', ...self::AMOUNT],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'unit_code.regex' => 'The unit code must be two or three capital letters or digits, for example KGM.',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'sku' => 'SKU',
            'default_tax_rate_id' => 'default tax rate',
        ];
    }
}
