<?php

namespace Tests\Support;

use App\Tenancy\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * Stands in for any model that belongs to a company. It reuses an existing table, so no test table is needed.
 */
class ScopedRecord extends Model
{
    use BelongsToCompany, HasUlids;

    protected $table = 'company_members';

    protected $guarded = [];
}
