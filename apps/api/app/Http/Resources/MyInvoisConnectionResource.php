<?php

namespace App\Http\Resources;

use App\Models\MyInvoisConnection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Never add the secrets here.
 *
 * @mixin MyInvoisConnection
 */
class MyInvoisConnectionResource extends JsonResource
{
    private const SHOWN_CHARACTERS = 4;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'client_id_ending' => mb_substr($this->client_id, -self::SHOWN_CHARACTERS),
            'last_verified_at' => $this->last_verified_at,
        ];
    }
}
