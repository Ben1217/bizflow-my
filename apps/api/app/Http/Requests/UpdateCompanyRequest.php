<?php

namespace App\Http\Requests;

use App\Enums\IdType;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\Attributes\FailOnUnknownFields;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Lengths match the companies table, which follows the limits LHDN publishes.
 */
#[FailOnUnknownFields]
class UpdateCompanyRequest extends FormRequest
{
    private const NRIC_DIGITS = 12;

    /**
     * A MyKad shows its number with dashes, and LHDN wants only the digits.
     */
    protected function prepareForValidation(): void
    {
        $number = $this->input('registration_number');
        if ($this->isNric() && is_string($number)) {
            $this->merge(['registration_number' => preg_replace('/[\s-]+/', '', $number)]);
        }
    }

    /**
     * PUT replaces the whole profile, so every field must be sent, even when it is empty.
     *
     * @return array<string, list<string|ValidationRule>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:300'],
            'tin' => ['present', 'nullable', 'string', 'alpha_num:ascii', 'max:14'],
            'registration_type' => ['required', 'string', Rule::enum(IdType::class)],
            'registration_number' => [
                'present', 'nullable', 'string',
                $this->isNric() ? 'digits:'.self::NRIC_DIGITS : "max:{$this->longestRegistrationNumber()}",
            ],
            'sst_number' => ['present', 'nullable', 'string', 'max:35'],
            'msic_code' => ['present', 'nullable', 'string', 'digits:5'],
            'address_line_1' => ['present', 'nullable', 'string', 'max:150'],
            'address_line_2' => ['present', 'nullable', 'string', 'max:150'],
            'address_line_3' => ['present', 'nullable', 'string', 'max:150'],
            'postcode' => ['present', 'nullable', 'string', 'max:50'],
            'city' => ['present', 'nullable', 'string', 'max:50'],
            'state' => ['present', 'nullable', 'string', 'max:50'],
            'country_code' => ['present', 'nullable', 'string', 'regex:/^[A-Z]{3}$/D'],
            'phone' => ['present', 'nullable', 'string', 'max:20', 'regex:/^\+?[0-9 ()-]+$/D'],
            'email' => ['present', 'nullable', 'string', 'email', 'max:320'],
            'allow_negative_stock' => ['required', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'registration_number.digits' => 'A MyKad number has '.self::NRIC_DIGITS.' digits.',
            'country_code.regex' => 'The country code must be three capital letters, for example MYS.',
            'phone.regex' => 'The phone may only contain digits, spaces, brackets, dashes and a leading plus sign.',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'tin' => 'TIN',
            'sst_number' => 'SST number',
            'msic_code' => 'MSIC code',
        ];
    }

    private function isNric(): bool
    {
        return $this->input('registration_type') === IdType::Nric->value;
    }

    private function longestRegistrationNumber(): int
    {
        $type = $this->input('registration_type');

        return (is_string($type) ? IdType::tryFrom($type)?->maxLength() : null) ?? IdType::LONGEST;
    }
}
