<?php

namespace App\Enums;

/**
 * Whether LHDN confirmed a TIN. The check itself, and its results, arrive in M3.
 */
enum TinStatus: string
{
    case NotChecked = 'not_checked';
}
