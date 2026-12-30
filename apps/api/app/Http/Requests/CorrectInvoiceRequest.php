<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\HasIdempotencyKey;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Needs an Idempotency-Key header, so that a repeated request cannot correct an invoice twice.
 */
class CorrectInvoiceRequest extends PreviewCorrectionRequest
{
    use HasIdempotencyKey {
        attributes as private keyAttributes;
    }

    /**
     * @return array<string, list<string|Closure|ValidationRule|\Stringable>>
     */
    public function rules(): array
    {
        return [self::KEY => self::KEY_RULES, ...parent::rules()];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [...$this->keyAttributes(), ...parent::attributes()];
    }
}
