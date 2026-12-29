<?php

namespace App\Models;

use App\Tenancy\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * What an invoice said before a correction. Only the CorrectInvoice action may add them.
 *
 * @property int $version the one that was replaced
 * @property array<string, mixed> $content
 */
#[Hidden(['content'])]
class SalesDocumentCorrection extends Model
{
    use BelongsToCompany, HasUlids;

    public const UPDATED_AT = null;

    protected static function booted(): void
    {
        $refuse = fn () => throw new LogicException('Older versions of an invoice are never changed or deleted.');
        static::updating($refuse);
        static::deleting($refuse);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'content' => 'encrypted:array',
        ];
    }
}
