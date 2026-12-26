<?php

namespace App\Enums;

/**
 * Why a submission is still pending.
 */
enum SubmissionProblem: string
{
    case LoginRefused = 'login_refused';
    case Unavailable = 'unavailable';
    // After it required reconciliation, a search showed that LHDN does not have it.
    case NotFound = 'not_found';
    case Unexpected = 'unexpected';
}
