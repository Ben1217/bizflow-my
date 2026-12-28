<?php

namespace App\MyInvois;

/**
 * What the app asks LHDN for.
 */
enum ApiCall: string
{
    case Login = 'login';
    case CheckTin = 'check_tin';
    case Submit = 'submit';
    case Search = 'search';
    case SubmissionStatus = 'submission_status';
    case DocumentDetails = 'document_details';
    case Cancel = 'cancel';
}
