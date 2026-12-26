<?php

namespace App\Http\Requests;

use App\Actions\RecordPayment;
use App\Enums\PaymentMethod;
use App\Http\Requests\Concerns\HasIdempotencyKey;
use App\Models\SalesDocument;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\Attributes\FailOnUnknownFields;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;

/**
 * Needs an Idempotency-Key header, so that a repeated request cannot record a payment twice. Lengths match the
 * payments table. RecordPayment compares the amount with the balance.
 *
 * @phpstan-import-type PaymentInput from RecordPayment
 */
#[FailOnUnknownFields]
class RecordPaymentRequest extends FormRequest
{
    use HasIdempotencyKey;

    // An older date is a typing mistake, such as the year 0026. The form in apps/web has the same limit.
    private const FIRST_DATE = '2000-01-01';

    /**
     * @return array<string, list<string|ValidationRule|\Stringable>>
     */
    public function rules(): array
    {
        return [
            self::KEY => self::KEY_RULES,
            // Text, because a JSON number may already have lost decimals.
            'amount' => ['bail', 'required', 'string', 'numeric', 'decimal:0,2', 'gt:0', 'max:9999999999999.99'],
            'paid_on' => [
                'bail', 'required', 'string', 'date_format:Y-m-d',
                'after_or_equal:'.self::FIRST_DATE, 'before_or_equal:'.SalesDocument::today(),
            ],
            'method' => ['bail', 'required', 'string', Rule::enum(PaymentMethod::class)],
            'reference' => ['present', 'nullable', 'string', 'max:100'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'amount.gt' => 'The amount must be more than zero.',
            'paid_on.after_or_equal' => 'The payment date cannot be before 2000. Check the year.',
            'paid_on.before_or_equal' => 'The payment date cannot be in the future.',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [self::KEY => 'Idempotency-Key header', 'paid_on' => 'payment date', 'method' => 'payment method'];
    }

    /**
     * @return PaymentInput
     */
    public function payment(): array
    {
        /** @var PaymentInput $input the rules above guarantee this shape */
        $input = Arr::except($this->validated(), self::KEY);

        return $input;
    }
}
