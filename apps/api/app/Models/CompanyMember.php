<?php

namespace App\Models;

use App\Enums\CompanyRole;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Relations\Pivot;

class CompanyMember extends Pivot
{
    use HasUlids;

    protected $table = 'company_members';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['role' => CompanyRole::class];
    }
}
