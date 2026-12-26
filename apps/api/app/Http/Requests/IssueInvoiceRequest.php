<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\HasIdempotencyKey;
use Illuminate\Foundation\Http\Attributes\FailOnUnknownFields;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Needs an Idempotency-Key header, so that a repeated request cannot issue an invoice twice.
 */
#[FailOnUnknownFields]
class IssueInvoiceRequest extends FormRequest
{
    use HasIdempotencyKey;

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            self::KEY => self::KEY_RULES,
            'version' => ['required', 'integer', 'min:1'],
        ];
    }
}
