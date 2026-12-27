<?php

namespace App\Models;

use App\Enums\StockReason;
use App\Tenancy\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One change of stock. Only the ChangeStock action may add them.
 *
 * @property numeric-string $quantity
 */
class StockMovement extends Model
{
    use BelongsToCompany, HasUlids;

    public const UPDATED_AT = null;

    // Laravel drops the microseconds by default, and the history is ordered by them.
    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected static function booted(): void
    {
        $refuse = fn () => throw new LogicException('Stock movements are never changed or deleted.');
        static::updating($refuse);
        static::deleting($refuse);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'reason' => StockReason::class,
            'quantity' => 'decimal:4',
            'level_after' => 'decimal:4',
        ];
    }
}
