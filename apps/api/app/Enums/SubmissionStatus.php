<?php

namespace App\Enums;

enum SubmissionStatus: string
{
    // Not sent yet, or sent without an answer.
    case Pending = 'pending';
    case Accepted = 'accepted';
    case Rejected = 'rejected';
    // Sent without an answer, and LHDN turned out not to have it.
    case Lost = 'lost';
}
