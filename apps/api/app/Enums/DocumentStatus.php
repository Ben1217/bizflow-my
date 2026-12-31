<?php

namespace App\Enums;

enum DocumentStatus: string
{
    case Draft = 'draft';
    // Issued, and waiting to be sent to LHDN.
    case Queued = 'queued';
    // It was sent without a clear answer, and a search could not tell whether LHDN has it. Only the user sends it again.
    case ReconciliationRequired = 'needs_reconciliation';
    // A credit or debit note from before the app sent them to LHDN. It waits for the user. An invoice never has it.
    case NotSent = 'not_sent';
    // LHDN has it, but has not said yet whether it is valid.
    case Submitted = 'submitted';
    case Valid = 'valid';
    // LHDN took it, but found mistakes in it.
    case Invalid = 'invalid';
    // LHDN refused to take it.
    case Rejected = 'rejected';
    // By the user, and at LHDN too when it was valid there. Only FinishCancellation sets it.
    case Cancelled = 'cancelled';

    /**
     * Whether LHDN has it, so that it must not be sent again.
     */
    public function isWithLhdn(): bool
    {
        return in_array($this, [self::Submitted, self::Valid, self::Invalid], true);
    }

    /**
     * Whether a job may still send it, or search for it at LHDN.
     */
    public function isWaitingToBeSent(): bool
    {
        return in_array($this, [self::Queued, self::ReconciliationRequired], true);
    }

    /**
     * Whether LHDN refused it, so that nobody has a valid document of it.
     */
    public function canBeCorrected(): bool
    {
        return in_array($this, [self::Invalid, self::Rejected], true);
    }

    /**
     * Whether LHDN is done with it. Before that, it could still become valid there.
     */
    public function canBeCancelled(): bool
    {
        return in_array($this, [self::NotSent, self::Valid, self::Invalid, self::Rejected], true);
    }
}
