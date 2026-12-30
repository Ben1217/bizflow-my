<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\HasIdempotencyKey;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Needs an Idempotency-Key header, so that a repeated request cannot credit an invoice twice.
 */
class CreateCreditNoteRequest extends PreviewCreditNoteRequest
{
    use HasIdempotencyKey {
        attributes as private keyAttributes;
    }

    /**
     * @return array<string, list<string|ValidationRule|\Stringable>>
     */
    public function rules(): array
    {
        return [
            self::KEY => self::KEY_RULES,
            // The length matches the note_reason column.
            'reason' => ['required', 'string', 'max:300'],
            ...parent::rules(),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [...$this->keyAttributes(), ...parent::attributes()];
    }
}
