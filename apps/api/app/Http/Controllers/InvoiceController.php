<?php

namespace App\Http\Controllers;

use App\Http\Requests\SaveInvoiceRequest;
use App\Http\Resources\InvoiceResource;
use App\Invoicing\DraftInvoices;
use App\Models\Company;
use App\Models\SalesDocument;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Attributes\Controllers\Authorize;

class InvoiceController extends Controller
{
    public function __construct(private readonly DraftInvoices $draftInvoices) {}

    #[Authorize('create', SalesDocument::class)]
    public function store(SaveInvoiceRequest $request): InvoiceResource
    {
        /** @var User $user */
        $user = $request->user();

        return new InvoiceResource($this->draftInvoices->create($request->invoice(), $user));
    }

    #[Authorize('view', 'invoice')]
    public function show(Company $company, SalesDocument $invoice): InvoiceResource
    {
        return new InvoiceResource($invoice->load(SalesDocument::SHOWN_RELATIONS));
    }

    #[Authorize('update', 'invoice')]
    public function update(SaveInvoiceRequest $request, Company $company, SalesDocument $invoice): InvoiceResource
    {
        return new InvoiceResource(
            $this->draftInvoices->update($invoice, $request->integer('version'), $request->invoice()),
        );
    }

    #[Authorize('delete', 'invoice')]
    public function destroy(Request $request, Company $company, SalesDocument $invoice): Response
    {
        $request->validate(['version' => ['required', 'integer', 'min:1']]);
        $this->draftInvoices->delete($invoice, $request->integer('version'));

        return response()->noContent();
    }
}
