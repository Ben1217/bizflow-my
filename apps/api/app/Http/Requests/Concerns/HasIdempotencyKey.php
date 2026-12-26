<?php

namespace App\Http\Requests\Concerns;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Reads the Idempotency-Key header as if it were a field, so that it is validated with the rest. The rules still have
 * to name it.
 *
 * @phpstan-require-extends FormRequest
 */
trait HasIdempotencyKey
{
    protected const KEY = 'idempotency_key';

    // The length matches the columns that hold the keys.
    protected const KEY_RULES = ['required', 'string', 'max:100'];

    /**
     * Only the header counts, also when the body has a field with this name.
     *
     * @return array<string, mixed>
     */
    public function validationData(): array
    {
        return [...parent::validationData(), self::KEY => $this->header('Idempotency-Key')];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [self::KEY => 'Idempotency-Key header'];
    }

    public function idempotencyKey(): string
    {
        return $this->validated(self::KEY);
    }
}
