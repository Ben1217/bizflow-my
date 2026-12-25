<?php

namespace App\Http\Resources;

use App\Models\TaxRate;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin TaxRate
 */
class TaxRateResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'tax_type_code' => $this->tax_type_code,
            'percentage' => $this->percentage,
            'is_exempt' => $this->is_exempt,
            'exemption_reason' => $this->exemption_reason,
        ];
    }
}
