<?php

namespace App\Models;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use Illuminate\Database\Eloquent\Attributes\Hidden;

/**
 * Raises what the buyer owes. It never changes the stock. Only CreateDebitNote may add them, and only
 * FinishCancellation may cancel them.
 */
#[Hidden(['company_snapshot', 'customer_snapshot'])]
class DebitNote extends Note
{
    protected const TYPE = DocumentType::DebitNote;

    protected $attributes = [
        'type' => DocumentType::DebitNote->value,
        'status' => DocumentStatus::Draft->value,
        'version' => 1,
    ];
}
