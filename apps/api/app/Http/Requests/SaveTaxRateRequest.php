<?php

namespace App\Http\Requests;

use App\Enums\TaxType;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\Attributes\FailOnUnknownFields;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Used to create and to replace a tax rate, so every field must be sent. Lengths match the tax_rates table.
 */
#[FailOnUnknownFields]
class SaveTaxRateRequest extends FormRequest
{
    /**
     * @return array<string, list<string|ValidationRule>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            'tax_type_code' => ['required', 'string', Rule::enum(TaxType::class)],
            'percentage' => ['required', 'numeric', 'decimal:0,2', 'between:0,100'],
            'is_exempt' => ['required', 'boolean'],
            'exemption_reason' => ['present', 'nullable', 'required_if_accepted:is_exempt', 'string', 'max:300'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'exemption_reason.required_if_accepted' => 'An exempt tax rate needs a reason.',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'tax_type_code' => 'tax type',
            'is_exempt' => 'exempt',
        ];
    }
}
