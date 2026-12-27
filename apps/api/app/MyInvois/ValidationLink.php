<?php

namespace App\MyInvois;

use App\Models\SalesDocument;

/**
 * LHDN's public page of a valid invoice. Anyone who has the link can see the invoice there, so it is only for members
 * of the company and for the PDF, and it never belongs in a log. The format is from LHDN (read 2026-12-27):
 * https://sdk.myinvois.hasil.gov.my/faq/
 */
class ValidationLink
{
    public static function of(SalesDocument $invoice): ?string
    {
        $submission = $invoice->validSubmission();
        if ($submission === null || blank($submission->document_uuid) || blank($submission->long_id)) {
            return null;
        }

        return ServerAddress::of('portal_url')
            .'/'.rawurlencode($submission->document_uuid)
            .'/share/'.rawurlencode($submission->long_id);
    }
}
