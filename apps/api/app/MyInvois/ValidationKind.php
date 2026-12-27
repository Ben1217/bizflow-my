<?php

namespace App\MyInvois;

enum ValidationKind
{
    case InProgress;
    case Valid;
    case Invalid;
    // LHDN says that it is invalid, but the reasons could not be loaded.
    case InvalidWithoutReasons;
    case Cancelled;
    case TokenRefused;
    // The answer says nothing about the document.
    case Unknown;
}
