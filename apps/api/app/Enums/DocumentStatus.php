<?php

namespace App\Enums;

enum DocumentStatus: string
{
    case Draft = 'draft';
    // Issued, and waiting to be sent to LHDN.
    case Queued = 'queued';
    // It was sent without a clear answer, and a search could not tell whether LHDN has it. Only the user sends it again.
    case ReconciliationRequired = 'needs_reconciliation';
    // LHDN has it, but has not said yet whether it is valid.
    case Submitted = 'submitted';
    // LHDN refused to take it.
    case Rejected = 'rejected';
}
