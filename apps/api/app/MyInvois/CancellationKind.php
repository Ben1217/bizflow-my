<?php

namespace App\MyInvois;

enum CancellationKind
{
    case Cancelled;
    // More than 72 hours after LHDN found it valid.
    case TooLate;
    // A credit or debit note at LHDN is about this document.
    case Referenced;
    case Refused;
    // LHDN did not look at it, for example because it is busy.
    case NotTaken;
    case TokenRefused;
    // LHDN may or may not have cancelled it.
    case Unclear;
}
