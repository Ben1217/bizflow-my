<?php

namespace App\Http\Resources;

use App\Models\Company;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin User
 */
class CurrentUserResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'user' => [
                'id' => $this->id,
                'name' => $this->name,
                'email' => $this->email,
            ],
            'companies' => $this->companies->map(fn (Company $company): array => [
                'id' => $company->id,
                'name' => $company->name,
            ]),
            // An owner may do everything, and until other roles exist everyone is an owner.
            'abilities' => ['*'],
        ];
    }
}
