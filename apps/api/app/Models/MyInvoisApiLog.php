<?php

namespace App\Models;

use App\MyInvois\ApiCall;
use App\Tenancy\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * That LHDN was called, and never what was said. CallLog writes it.
 */
class MyInvoisApiLog extends Model
{
    use BelongsToCompany, HasUlids;

    public const UPDATED_AT = null;

    // Laravel would call it my_invois_api_logs.
    protected $table = 'myinvois_api_logs';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['call_name' => ApiCall::class];
    }
}
