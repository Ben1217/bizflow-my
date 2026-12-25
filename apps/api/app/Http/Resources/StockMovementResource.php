<?php

namespace App\Http\Resources;

use App\Models\StockMovement;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin StockMovement
 */
class StockMovementResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'reason' => $this->reason,
            'quantity' => $this->quantity,
            'level_after' => $this->level_after,
            'note' => $this->note,
            'user' => $this->user?->name,
            'created_at' => $this->created_at,
        ];
    }
}
