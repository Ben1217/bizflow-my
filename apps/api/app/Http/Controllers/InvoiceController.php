<?php

namespace App\Http\Controllers;

use App\Actions\CancelDocument;
use App\Actions\IssueInvoice;
use App\Actions\RequestSubmission;
use App\Actions\RequestValidation;
use App\Enums\DocumentStatus;
use App\Http\Requests\CancelInvoiceRequest;
use App\Http\Requests\IssueInvoiceRequest;
use App\Http\Requests\SaveInvoiceRequest;
use App\Http\Resources\InvoiceListResource;
use App\Http\Resources\InvoiceResource;
use App\Invoicing\DraftInvoices;
use App\Models\Company;
use App\Models\SalesDocument;
use App\Models\User;
use App\MyInvois\WaitingInvoices;
use App\Tenancy\CompanyBuilder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Routing\Attributes\Controllers\Authorize;
use Illuminate\Validation\Rule;

class InvoiceController extends Controller
{
    private const PER_PAGE = 20;

    // Not a status of its own, but the list filters by it in the same way.
    private const NEEDS_ATTENTION = 'needs_attention';

    public function __construct(private readonly DraftInvoices $draftInvoices) {}

    #[Authorize('viewAny', SalesDocument::class)]
    public function index(Request $request): AnonymousResourceCollection
    {
        $request->validate([
            'search' => ['nullable', 'string', 'max:300'],
            'status' => ['bail', 'nullable', 'string', Rule::in([self::NEEDS_ATTENTION, ...array_column(DocumentStatus::cases(), 'value')])],
        ]);

        // IDs start with the time of creation, so this shows the newest invoices first.
        return InvoiceListResource::collection(
            SalesDocument::query()
                ->with(['customer', 'submissions'])
                ->withBalanceSums()
                ->when($request->filled('status'), fn (CompanyBuilder $query) => $request->input('status') === self::NEEDS_ATTENTION
                    ? $query->tap(WaitingInvoices::needingAttention(...))
                    : $query->where('status', $request->input('status')))
                ->matching($request->string('search')->value())
                ->orderByDesc('id')
                ->paginate(self::PER_PAGE),
        );
    }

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

    #[Authorize('view', 'invoice')]
    #[Authorize('create', SalesDocument::class)]
    public function duplicate(Request $request, Company $company, SalesDocument $invoice): InvoiceResource
    {
        /** @var User $user */
        $user = $request->user();

        return new InvoiceResource($this->draftInvoices->duplicate($invoice, $user));
    }

    #[Authorize('issue', 'invoice')]
    public function issue(
        IssueInvoiceRequest $request,
        Company $company,
        SalesDocument $invoice,
        IssueInvoice $issueInvoice,
    ): InvoiceResource {
        /** @var User $user */
        $user = $request->user();

        return new InvoiceResource(
            $issueInvoice->handle($invoice, $request->integer('version'), $request->idempotencyKey(), $user),
        );
    }

    #[Authorize('send', 'invoice')]
    public function send(Request $request, Company $company, SalesDocument $invoice, RequestSubmission $requestSubmission): InvoiceResource
    {
        /** @var User $user */
        $user = $request->user();

        return new InvoiceResource($requestSubmission->handle($invoice, $user));
    }

    #[Authorize('send', 'invoice')]
    public function check(Request $request, Company $company, SalesDocument $invoice, RequestValidation $requestValidation): InvoiceResource
    {
        /** @var User $user */
        $user = $request->user();

        return new InvoiceResource($requestValidation->handle($invoice, $user));
    }

    #[Authorize('cancel', 'invoice')]
    public function cancel(CancelInvoiceRequest $request, Company $company, SalesDocument $invoice, CancelDocument $cancelDocument): InvoiceResource
    {
        /** @var User $user */
        $user = $request->user();

        return new InvoiceResource($cancelDocument->handle($invoice, $request->validated('reason'), $user));
    }

    #[Authorize('delete', 'invoice')]
    public function destroy(Request $request, Company $company, SalesDocument $invoice): Response
    {
        $request->validate(['version' => ['required', 'integer', 'min:1']]);
        $this->draftInvoices->delete($invoice, $request->integer('version'));

        return response()->noContent();
    }
}
