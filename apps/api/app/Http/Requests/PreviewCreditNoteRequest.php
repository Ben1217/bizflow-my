<?php

namespace App\Http\Requests;

use App\Invoicing\PrepareCreditNote;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\Attributes\FailOnUnknownFields;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Each line credits either a quantity or an amount before tax. PrepareCreditNote compares them with what is left.
 *
 * @phpstan-import-type CreditLineInput from PrepareCreditNote
 */
#[FailOnUnknownFields]
class PreviewCreditNoteRequest extends FormRequest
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
            // Text, because a JSON number may already have lost decimals.
            'lines.*.quantity' => ['bail', 'required_without:lines.*.amount', 'string', 'numeric', 'decimal:0,4', 'gt:0', 'max:99999999999.9999'],
            'lines.*.amount' => ['bail', 'prohibits:lines.*.quantity', 'string', 'numeric', 'decimal:0,2', 'gt:0', 'max:9999999999999.99'],
            // Must be answered, because guessing it would make the stock wrong.
            'lines.*.goods_returned' => ['bail', 'required_with:lines.*.quantity', 'missing_with:lines.*.amount', 'boolean:strict'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'lines.*.quantity.required_without' => 'Enter a quantity or an amount.',
            'lines.*.quantity.gt' => 'The quantity must be more than zero.',
            'lines.*.amount.gt' => 'The amount must be more than zero.',
            'lines.*.amount.prohibits' => 'Enter either a quantity or an amount.',
            'lines.*.goods_returned.required_with' => 'Say whether the goods came back.',
            'lines.*.goods_returned.missing_with' => 'Goods can only come back with a quantity.',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ['lines.*.line' => 'line', 'lines.*.quantity' => 'quantity', 'lines.*.amount' => 'amount', 'lines.*.goods_returned' => 'returned goods'];
    }

    /**
     * @return list<CreditLineInput>
     */
    public function creditLines(): array
    {
        /** @var list<CreditLineInput> $lines the rules above guarantee this shape */
        $lines = array_map(fn (array $line): array => [
            ...$line,
            'line' => (int) $line['line'],
            ...(isset($line['goods_returned']) ? ['goods_returned' => (bool) $line['goods_returned']] : []),
        ], $this->validated('lines'));

        return $lines;
    }
}
