<?php

namespace App\Models;

use App\Tenancy\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One action of a user, or of the app itself. The details must not contain personal data.
 *
 * @property array<string, mixed>|null $details
 */
class AuditLog extends Model
{
    use BelongsToCompany, HasUlids;

    public const UPDATED_AT = null;

    // Laravel drops the microseconds by default, and the log is ordered by them.
    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected static function booted(): void
    {
        $refuse = fn () => throw new LogicException('Audit logs are never changed or deleted.');
        static::updating($refuse);
        static::deleting($refuse);
    }

    public static function ofPayment(string $action, Payment $payment, User $user): void
    {
        (new self)->forceFill([
            'user_id' => $user->id,
            'action' => $action,
            'subject_type' => 'payment',
            'subject_id' => $payment->id,
            'details' => ['invoice_id' => $payment->sales_document_id, 'amount' => $payment->amount],
        ])->save();
    }

    /**
     * @param  User|null  $user  none when the app did it by itself
     * @param  array<string, mixed>  $details
     */
    public static function ofDocument(string $action, SalesDocument $document, ?User $user, array $details = []): void
    {
        (new self)->forceFill([
            'user_id' => $user?->id,
            'action' => $action,
            'subject_type' => $document->type->value,
            'subject_id' => $document->id,
            'details' => [
                'number' => $document->number,
                ...($document instanceof Note ? ['invoice_id' => $document->original_document_id] : []),
                ...$details,
            ],
        ])->save();
    }

    public static function ofMyInvoisConnection(string $action, MyInvoisConnection $connection, User $user): void
    {
        (new self)->forceFill([
            'user_id' => $user->id,
            'action' => $action,
            'subject_type' => 'myinvois_connection',
            'subject_id' => $connection->id,
        ])->save();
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
        return ['details' => 'array'];
    }
}
