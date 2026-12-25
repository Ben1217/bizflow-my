<?php

namespace App\Models;

use App\Tenancy\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * One action of a user. The details must not contain personal data.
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

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['details' => 'array'];
    }
}
