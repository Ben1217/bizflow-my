<?php

namespace App\Http\Requests;

use App\Enums\StockReason;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\Attributes\FailOnUnknownFields;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ConditionalRules;
use Illuminate\Validation\Rule;

/**
 * A manual change of stock. Lengths match the stock_movements table.
 */
#[FailOnUnknownFields]
class AdjustStockRequest extends FormRequest
{
    /**
     * @return array<string, list<string|ValidationRule|ConditionalRules>>
     */
    public function rules(): array
    {
        // Only a stocktake can find nothing. Its quantity is what was counted, not the difference.
        $isStocktake = $this->input('reason') === StockReason::Stocktake->value;
        $lowest = Rule::when($isStocktake, ['min:0'], ['gt:0']);

        return [
            'reason' => ['bail', 'required', 'string', Rule::enum(StockReason::class)->except([StockReason::Sale, StockReason::SaleCancelled])],
            // Text, because a JSON number may already have lost decimals.
            'quantity' => ['bail', 'required', 'string', 'numeric', 'decimal:0,4', $lowest, 'max:99999999999.9999'],
            'note' => ['present', 'nullable', 'string', 'max:300'],
        ];
    }
}
