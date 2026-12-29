<?php

namespace App\Http\Requests;

use App\Invoicing\PrepareCorrection;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The whole invoice as it should be, like a draft. Each line says which saved line it was, and whether it keeps the tax
 * that was saved there. Otherwise it gets the tax rate of today.
 *
 * @phpstan-import-type CorrectionInput from PrepareCorrection
 */
class PreviewCorrectionRequest extends SaveInvoiceRequest
{
    private const DETAILS = ['bail', 'required', 'string', 'in:'.PrepareCorrection::SAVED.','.PrepareCorrection::CURRENT];

    /**
     * @return array<string, list<string|Closure|ValidationRule|\Stringable>>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'customer_details' => self::DETAILS,
            'company_details' => self::DETAILS,
            'lines.*.saved_line' => ['bail', 'present', 'nullable', 'integer', 'min:1', 'distinct'],
            'lines.*.keeps_saved_tax' => ['bail', 'required', Rule::in([true, false])],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            ...parent::attributes(),
            'customer_details' => 'customer details',
            'company_details' => 'company details',
            'lines.*.saved_line' => 'saved line',
            'lines.*.keeps_saved_tax' => 'saved tax',
        ];
    }

    /**
     * @return list<Closure(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            foreach ($this->correction()['lines'] as $index => $line) {
                if ($line['keeps_saved_tax'] && $line['saved_line'] === null) {
                    $validator->errors()->add("lines.{$index}.keeps_saved_tax", 'A new line has no saved tax.');
                }
                if ($line['keeps_saved_tax'] && $line['tax_rate_id'] !== null) {
                    $validator->errors()->add("lines.{$index}.tax_rate_id", 'Choose either the saved tax or a tax rate.');
                }
            }
        }];
    }

    /**
     * What the user entered, without the version.
     *
     * @return CorrectionInput
     */
    public function correction(): array
    {
        /** @var CorrectionInput $input the rules above guarantee this shape */
        $input = Arr::except($this->all(), 'version');

        return [
            ...$input,
            'round_to_five_sen' => $this->boolean('round_to_five_sen'),
            'lines' => array_map(fn (array $line): array => [
                ...$line,
                'saved_line' => $line['saved_line'] === null ? null : (int) $line['saved_line'],
                'keeps_saved_tax' => (bool) $line['keeps_saved_tax'],
            ], $input['lines']),
        ];
    }
}
