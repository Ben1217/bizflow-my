<?php

namespace App\Http\Requests;

use App\Enums\TaxType;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\Attributes\FailOnUnknownFields;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ConditionalRules;
use Illuminate\Validation\Rule;

/**
 * Used to create and to replace a tax rate, so every field must be sent. Lengths match the tax_rates table.
 */
#[FailOnUnknownFields]
class SaveTaxRateRequest extends FormRequest
{
    /**
     * @return array<string, list<string|ValidationRule|ConditionalRules>>
     */
    public function rules(): array
    {
        // An exempt rate and LHDN's tax type for exemptions always go together, and nothing is charged.
        $exemptType = TaxType::Exempt->value;
        $isExempt = $this->boolean('is_exempt');
        $exemptTypeOnly = Rule::when($isExempt, ["in:{$exemptType}"]);
        $percentageRange = Rule::when($isExempt, ['size:0'], ['between:0,100']);

        return [
            'name' => ['required', 'string', 'max:100'],
            'tax_type_code' => ['bail', 'required', 'string', Rule::enum(TaxType::class), $exemptTypeOnly],
            'percentage' => ['required', 'numeric', 'decimal:0,2', $percentageRange],
            'is_exempt' => ['bail', 'required', 'boolean', "accepted_if:tax_type_code,{$exemptType}"],
            'exemption_reason' => ['present', 'nullable', 'required_if_accepted:is_exempt', 'string', 'max:300'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        // The form shows the same messages, see apps/web/app/utils/exemptionErrors.ts.
        return [
            'tax_type_code.in' => 'An exempt tax rate must use tax type E (Tax exemption).',
            'percentage.size' => 'An exempt tax rate must be 0%.',
            'is_exempt.accepted_if' => 'Tax type E (Tax exemption) must be marked as exempt.',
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
