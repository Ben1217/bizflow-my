<?php

namespace App\Models;

use App\Enums\DocumentType;
use App\Tenancy\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * The number that the company's next document of this type gets.
 */
class DocumentSequence extends Model
{
    use BelongsToCompany, HasUlids;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['document_type' => DocumentType::class, 'next_number' => 'integer'];
    }
}
