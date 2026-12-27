<?php

namespace App\Enums;

/**
 * Why a submission is still pending, or why the result of an accepted one is not known.
 */
enum SubmissionProblem: string
{
    case LoginRefused = 'login_refused';
    case Unavailable = 'unavailable';
    // After it required reconciliation, a search showed that LHDN does not have it.
    case NotFound = 'not_found';
    // LHDN says that the invoice is invalid, but the reasons could not be loaded.
    case ReasonsMissing = 'reasons_missing';
    // Somebody cancelled it on LHDN's own site. Only older rows have it, because the invoice is now cancelled here too.
    case Cancelled = 'cancelled';
    case Unexpected = 'unexpected';
}
