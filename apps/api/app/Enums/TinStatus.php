<?php

namespace App\Enums;

/**
 * Whether LHDN confirmed that a TIN belongs to the ID of the same customer. Only CheckTin sets it.
 */
enum TinStatus: string
{
    case NotChecked = 'not_checked';
    case Valid = 'valid';
    // LHDN cannot find the two together, or considers them invalid.
    case Invalid = 'invalid';
}
