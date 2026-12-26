<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\Attributes\FailOnUnknownFields;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Needs an Idempotency-Key header, so that a repeated request cannot issue an invoice twice.
 */
#[FailOnUnknownFields]
class IssueInvoiceRequest extends FormRequest
{
    private const KEY = 'idempotency_key';

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            // The length matches the sales_documents table.
            self::KEY => ['required', 'string', 'max:100'],
            'version' => ['required', 'integer', 'min:1'],
        ];
    }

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

    public function issueKey(): string
    {
        return $this->validated(self::KEY);
    }
}
