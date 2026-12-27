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
    case Valid = 'valid';
    // LHDN took it, but found mistakes in it.
    case Invalid = 'invalid';
    // LHDN refused to take it.
    case Rejected = 'rejected';

    /**
     * Whether LHDN has it, so that it must not be sent again.
     */
    public function isWithLhdn(): bool
    {
        return in_array($this, [self::Submitted, self::Valid, self::Invalid], true);
    }
}
