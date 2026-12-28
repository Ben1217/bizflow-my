<?php

namespace App\Http\Resources;

use App\Models\Company;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Company
 */
class CompanyResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'tin' => $this->tin,
            'registration_type' => $this->registration_type,
            'registration_number' => $this->registration_number,
            'sst_number' => $this->sst_number,
            'msic_code' => $this->msic_code,
            'address_line_1' => $this->address_line_1,
            'address_line_2' => $this->address_line_2,
            'address_line_3' => $this->address_line_3,
            'postcode' => $this->postcode,
            'city' => $this->city,
            'state' => $this->state,
            'country_code' => $this->country_code,
            'phone' => $this->phone,
            'email' => $this->email,
            'allow_negative_stock' => $this->allow_negative_stock,
        ];
    }
}
