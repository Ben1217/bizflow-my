<?php

namespace App\Http\Resources;

use App\Models\Customer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Only what the list shows, so that ID numbers are not sent for a whole page of customers.
 *
 * @mixin Customer
 */
class CustomerListResource extends JsonResource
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
            'phone' => $this->phone,
            'email' => $this->email,
            'is_general_public' => $this->is_general_public,
        ];
    }
}
