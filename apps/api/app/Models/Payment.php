<?php

namespace App\Models;

use App\Enums\PaymentMethod;
use App\Tenancy\BelongsToCompany;
use Database\Factories\PaymentFactory;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Money received for an issued invoice. Only RecordPayment may add one, and only VoidPayment may void it.
 *
 * @property numeric-string $amount
 * @property Carbon $paid_on
 * @property PaymentMethod $method
 * @property Carbon|null $voided_at
 */
class Payment extends Model
{
    /** @use HasFactory<PaymentFactory> */
    use BelongsToCompany, HasFactory, HasUlids;

    private const CHANGES_WHEN_VOIDED = ['voided_at', 'voided_by', 'updated_at'];

    protected static function booted(): void
    {
        static::updating(function (Payment $payment): void {
            $isOnlyVoided = $payment->getOriginal('voided_at') === null
                && array_diff(array_keys($payment->getDirty()), self::CHANGES_WHEN_VOIDED) === [];

            if (! $isOnlyVoided) {
                throw new LogicException('A payment is never changed, only voided once.');
            }
        });
        static::deleting(fn () => throw new LogicException('A payment is never deleted, only voided.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'paid_on' => 'date',
            'method' => PaymentMethod::class,
            'voided_at' => 'datetime',
        ];
    }
}
