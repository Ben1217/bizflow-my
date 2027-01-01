<?php

namespace App\Http\Controllers;

use App\Actions\CancelDocument;
use App\Actions\CreateDebitNote;
use App\Actions\RequestSubmission;
use App\Actions\RequestValidation;
use App\Enums\DocumentType;
use App\Http\Requests\CancelNoteRequest;
use App\Http\Requests\CreateDebitNoteRequest;
use App\Http\Requests\PreviewDebitNoteRequest;
use App\Http\Resources\DebitNoteResource;
use App\Invoicing\PrepareDebitNote;
use App\Models\Company;
use App\Models\DebitNote;
use App\Models\SalesDocument;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Authorize;

class DebitNoteController extends Controller
{
    #[Authorize('view', 'invoice')]
    #[Authorize('create', DebitNote::class)]
    public function preview(
        PreviewDebitNoteRequest $request,
        Company $company,
        SalesDocument $invoice,
        PrepareDebitNote $prepareDebitNote,
    ): JsonResponse {
        $invoice->refuseUnlessNotesAllowed(DocumentType::DebitNote);
        $lines = $request->debitLines();

        return response()->json(['data' => $prepareDebitNote->handle($invoice, $lines)->preview(array_column($lines, 'line'))]);
    }

    #[Authorize('view', 'invoice')]
    #[Authorize('create', DebitNote::class)]
    public function store(
        CreateDebitNoteRequest $request,
        Company $company,
        SalesDocument $invoice,
        CreateDebitNote $createDebitNote,
    ): DebitNoteResource {
        /** @var User $user */
        $user = $request->user();

        return new DebitNoteResource($createDebitNote->handle(
            $invoice, $request->validated('reason'), $request->debitLines(), $request->idempotencyKey(), $user,
        ));
    }

    #[Authorize('view', 'debitNote')]
    public function show(Company $company, DebitNote $debitNote): DebitNoteResource
    {
        return new DebitNoteResource($debitNote->load(DebitNote::SHOWN_RELATIONS));
    }

    #[Authorize('send', 'debitNote')]
    public function send(Request $request, Company $company, DebitNote $debitNote, RequestSubmission $requestSubmission): DebitNoteResource
    {
        /** @var User $user */
        $user = $request->user();

        return new DebitNoteResource($requestSubmission->handle($debitNote, $user));
    }

    #[Authorize('send', 'debitNote')]
    public function check(Request $request, Company $company, DebitNote $debitNote, RequestValidation $requestValidation): DebitNoteResource
    {
        /** @var User $user */
        $user = $request->user();

        return new DebitNoteResource($requestValidation->handle($debitNote, $user));
    }

    #[Authorize('cancel', 'debitNote')]
    public function cancel(
        CancelNoteRequest $request,
        Company $company,
        DebitNote $debitNote,
        CancelDocument $cancelDocument,
    ): DebitNoteResource {
        /** @var User $user */
        $user = $request->user();

        return new DebitNoteResource($cancelDocument->handle($debitNote, $request->validated('reason'), $user));
    }
}
