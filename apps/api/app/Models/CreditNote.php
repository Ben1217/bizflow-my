<?php

namespace App\Models;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use Illuminate\Database\Eloquent\Attributes\Hidden;

/**
 * Lowers what the buyer owes. Only CreateCreditNote may add them, and only FinishCancellation may cancel them.
 */
#[Hidden(['company_snapshot', 'customer_snapshot'])]
class CreditNote extends Note
{
    protected const TYPE = DocumentType::CreditNote;

    protected $attributes = [
        'type' => DocumentType::CreditNote->value,
        'status' => DocumentStatus::Draft->value,
        'version' => 1,
    ];
}
