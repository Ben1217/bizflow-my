<?php

namespace App\Http\Requests;

use App\Invoicing\PrepareDebitNote;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\Attributes\FailOnUnknownFields;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Each line debits an amount before tax. There is no quantity, because a debit note never changes the stock.
 *
 * @phpstan-import-type DebitLineInput from PrepareDebitNote
 */
#[FailOnUnknownFields]
class PreviewDebitNoteRequest extends FormRequest
{
    private const MOST_LINES = 100;

    /**
     * @return array<string, list<string|ValidationRule|\Stringable>>
     */
    public function rules(): array
    {
        return [
            'lines' => ['bail', 'required', 'array', 'list', 'max:'.self::MOST_LINES],
            'lines.*' => ['array'],
            // The position of the line on the invoice.
            'lines.*.line' => ['bail', 'required', 'integer', 'min:1', 'distinct'],
            // Text, because a JSON number may already have lost decimals. The largest one still fits the column of the price.
            'lines.*.amount' => ['bail', 'required', 'string', 'numeric', 'decimal:0,2', 'gt:0', 'max:99999999999.99'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'lines.*.amount.required' => 'Enter an amount.',
            'lines.*.amount.gt' => 'The amount must be more than zero.',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ['lines.*.line' => 'line', 'lines.*.amount' => 'amount'];
    }

    /**
     * @return list<DebitLineInput>
     */
    public function debitLines(): array
    {
        /** @var list<DebitLineInput> $lines the rules above guarantee this shape */
        $lines = array_map(fn (array $line): array => [...$line, 'line' => (int) $line['line']], $this->validated('lines'));

        return $lines;
    }
}
