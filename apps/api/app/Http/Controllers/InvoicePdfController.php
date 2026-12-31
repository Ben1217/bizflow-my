<?php

namespace App\Http\Controllers;

use App\Enums\DocumentStatus;
use App\Invoicing\InvoicePdf;
use App\Models\Company;
use App\Models\CreditNote;
use App\Models\DebitNote;
use App\Models\SalesDocument;
use Illuminate\Http\Response;
use Illuminate\Routing\Attributes\Controllers\Authorize;

class InvoicePdfController extends Controller
{
    public function __construct(private readonly InvoicePdf $invoicePdf) {}

    #[Authorize('view', 'invoice')]
    public function invoice(Company $company, SalesDocument $invoice): Response
    {
        abort_if(
            $invoice->status === DocumentStatus::Draft,
            Response::HTTP_CONFLICT,
            'A draft has no PDF. Issue the invoice first.',
        );

        return $this->download($invoice);
    }

    #[Authorize('view', 'creditNote')]
    public function creditNote(Company $company, CreditNote $creditNote): Response
    {
        return $this->download($creditNote);
    }

    #[Authorize('view', 'debitNote')]
    public function debitNote(Company $company, DebitNote $debitNote): Response
    {
        return $this->download($debitNote);
    }

    private function download(SalesDocument $document): Response
    {
        return response($this->invoicePdf->render($document), Response::HTTP_OK, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => "attachment; filename={$document->number}.pdf",
            // It holds details of a customer, so no copy may stay behind in a cache.
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
