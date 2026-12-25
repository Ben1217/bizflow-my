<?php

namespace Tests\Fixtures\Models\Nested;

use Illuminate\Database\Eloquent\Model;

/**
 * Forgets BelongsToCompany on purpose, inside a subfolder, to prove that the model check finds it.
 */
class UnscopedRecord extends Model
{
    protected $table = 'company_members';
}
