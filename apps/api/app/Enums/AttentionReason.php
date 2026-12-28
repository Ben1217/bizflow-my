<?php

namespace App\Enums;

/**
 * Why the app no longer goes on with an issued invoice by itself, so that the user has to look at it.
 */
enum AttentionReason: string
{
    // LHDN may have it already, and only the user has it sent again.
    case Reconciliation = 'reconciliation';
    case LoginRefused = 'login_refused';
    case Unexpected = 'unexpected';
    // More than a day has passed.
    case TimedOut = 'timed_out';
}
