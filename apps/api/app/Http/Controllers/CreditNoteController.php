<?php

namespace App\Http\Controllers;

use App\Actions\CancelDocument;
use App\Actions\CreateCreditNote;
use App\Actions\RequestSubmission;
use App\Actions\RequestValidation;
use App\Enums\DocumentType;
use App\Http\Requests\CancelNoteRequest;
use App\Http\Requests\CreateCreditNoteRequest;
use App\Http\Requests\PreviewCreditNoteRequest;
use App\Http\Resources\CreditNoteResource;
use App\Invoicing\PrepareCreditNote;
use App\Models\Company;
use App\Models\CreditNote;
use App\Models\SalesDocument;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Authorize;

class CreditNoteController extends Controller
{
    #[Authorize('view', 'invoice')]
    #[Authorize('create', CreditNote::class)]
    public function preview(
        PreviewCreditNoteRequest $request,
        Company $company,
        SalesDocument $invoice,
        PrepareCreditNote $prepareCreditNote,
    ): JsonResponse {
        $invoice->refuseUnlessNotesAllowed(DocumentType::CreditNote);
        $lines = $request->creditLines();

        return response()->json(['data' => $prepareCreditNote->handle($invoice, $lines)->preview(array_column($lines, 'line'))]);
    }

    #[Authorize('view', 'invoice')]
    #[Authorize('create', CreditNote::class)]
    public function store(
        CreateCreditNoteRequest $request,
        Company $company,
        SalesDocument $invoice,
        CreateCreditNote $createCreditNote,
    ): CreditNoteResource {
        /** @var User $user */
        $user = $request->user();

        return new CreditNoteResource($createCreditNote->handle(
            $invoice, $request->validated('reason'), $request->creditLines(), $request->idempotencyKey(), $user,
        ));
    }

    #[Authorize('view', 'creditNote')]
    public function show(Company $company, CreditNote $creditNote): CreditNoteResource
    {
        return new CreditNoteResource($creditNote->load(CreditNote::SHOWN_RELATIONS));
    }

    #[Authorize('send', 'creditNote')]
    public function send(Request $request, Company $company, CreditNote $creditNote, RequestSubmission $requestSubmission): CreditNoteResource
    {
        /** @var User $user */
        $user = $request->user();

        return new CreditNoteResource($requestSubmission->handle($creditNote, $user));
    }

    #[Authorize('send', 'creditNote')]
    public function check(Request $request, Company $company, CreditNote $creditNote, RequestValidation $requestValidation): CreditNoteResource
    {
        /** @var User $user */
        $user = $request->user();

        return new CreditNoteResource($requestValidation->handle($creditNote, $user));
    }

    #[Authorize('cancel', 'creditNote')]
    public function cancel(
        CancelNoteRequest $request,
        Company $company,
        CreditNote $creditNote,
        CancelDocument $cancelDocument,
    ): CreditNoteResource {
        /** @var User $user */
        $user = $request->user();

        return new CreditNoteResource($cancelDocument->handle($creditNote, $request->validated('reason'), $user));
    }
}
