<?php

namespace App\Http\Controllers;

use App\Enums\DocumentStatus;
use App\Invoicing\InvoicePdf;
use App\Models\Company;
use App\Models\SalesDocument;
use Illuminate\Http\Response;
use Illuminate\Routing\Attributes\Controllers\Authorize;

class InvoicePdfController extends Controller
{
    #[Authorize('view', 'invoice')]
    public function __invoke(Company $company, SalesDocument $invoice, InvoicePdf $invoicePdf): Response
    {
        abort_if(
            $invoice->status === DocumentStatus::Draft,
            Response::HTTP_CONFLICT,
            'A draft has no PDF. Issue the invoice first.',
        );

        return response($invoicePdf->render($invoice), Response::HTTP_OK, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => "attachment; filename={$invoice->number}.pdf",
            // It holds details of a customer, so no copy may stay behind in a cache.
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
