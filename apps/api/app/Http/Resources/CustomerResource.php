<?php

namespace App\Http\Resources;

use App\Actions\CheckTin;
use App\Models\Customer;
use App\MyInvois\TinAdvice;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Customer
 */
class CustomerResource extends JsonResource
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
            'tin_status' => $this->tin_status,
            'tin_checked_at' => $this->tin_checked_at,
            'tin_advice' => TinAdvice::problem($this->resource),
            'tin_check_obstacle' => CheckTin::whyNot($this->resource),
            'id_type' => $this->id_type,
            'id_value' => $this->id_value,
            'sst_number' => $this->sst_number,
            'phone' => $this->phone,
            'email' => $this->email,
            'address_line_1' => $this->address_line_1,
            'address_line_2' => $this->address_line_2,
            'address_line_3' => $this->address_line_3,
            'postcode' => $this->postcode,
            'city' => $this->city,
            'state' => $this->state,
            'country_code' => $this->country_code,
            'is_general_public' => $this->is_general_public,
        ];
    }
}
