<?php

namespace App\MyInvois;

enum AnswerKind
{
    case Accepted;
    case Rejected;
    // LHDN did not look at it, for example because it is busy.
    case NotTaken;
    case TokenRefused;
    // LHDN may or may not have it.
    case Unknown;
    // A search showed that LHDN does not have it.
    case NotFound;
}
