<?php

namespace App\Http\Requests;

use App\Enums\IdType;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\Attributes\FailOnUnknownFields;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Used to create and to replace a customer, so every field must be sent, even when it is empty.
 * Lengths match the customers table.
 */
#[FailOnUnknownFields]
class SaveCustomerRequest extends FormRequest
{
    /**
     * @return array<string, list<string|ValidationRule>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:300'],
            'tin' => ['present', 'nullable', 'string', 'alpha_num:ascii', 'max:14'],
            'id_type' => ['present', 'nullable', 'required_with:id_value', 'string', Rule::enum(IdType::class)],
            'id_value' => ['present', 'nullable', 'required_with:id_type', 'string', "max:{$this->longestId()}"],
            'sst_number' => ['present', 'nullable', 'string', 'max:35'],
            'phone' => ['present', 'nullable', 'string', 'max:20', 'regex:/^\+?[0-9 ()-]+$/D'],
            'email' => ['present', 'nullable', 'string', 'email', 'max:320'],
            'address_line_1' => ['present', 'nullable', 'string', 'max:150'],
            'address_line_2' => ['present', 'nullable', 'string', 'max:150'],
            'address_line_3' => ['present', 'nullable', 'string', 'max:150'],
            'postcode' => ['present', 'nullable', 'string', 'max:50'],
            'city' => ['present', 'nullable', 'string', 'max:50'],
            'state' => ['present', 'nullable', 'string', 'max:50'],
            'country_code' => ['present', 'nullable', 'string', 'regex:/^[A-Z]{3}$/D'],
            'is_general_public' => ['required', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'id_type.required_with' => 'Choose the type of this ID.',
            'id_value.required_with' => 'Enter the ID that belongs to this type.',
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
            'id_type' => 'ID type',
            'id_value' => 'ID value',
            'sst_number' => 'SST number',
            'is_general_public' => 'general public',
        ];
    }

    private function longestId(): int
    {
        $type = $this->input('id_type');

        return (is_string($type) ? IdType::tryFrom($type)?->maxLength() : null) ?? IdType::LONGEST;
    }
}
