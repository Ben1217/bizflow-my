<?php

namespace Tests\Support;

use App\Tenancy\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * Stands in for customers, which arrive in Evening 5. It reuses an existing table, so no test table is needed.
 */
class ScopedRecord extends Model
{
    use BelongsToCompany, HasUlids;

    protected $table = 'company_members';

    protected $guarded = [];
}
