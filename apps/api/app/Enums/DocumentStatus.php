<?php

namespace App\Enums;

enum DocumentStatus: string
{
    case Draft = 'draft';
    // Issued, and waiting to be sent to LHDN.
    case Queued = 'queued';
}
