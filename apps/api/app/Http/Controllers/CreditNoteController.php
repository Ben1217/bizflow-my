<?php

namespace App\Http\Controllers;

use App\Actions\CancelCreditNote;
use App\Actions\CreateCreditNote;
use App\Http\Requests\CancelCreditNoteRequest;
use App\Http\Requests\CreateCreditNoteRequest;
use App\Http\Requests\PreviewCreditNoteRequest;
use App\Http\Resources\CreditNoteResource;
use App\Invoicing\PrepareCreditNote;
use App\Models\Company;
use App\Models\CreditNote;
use App\Models\SalesDocument;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Attributes\Controllers\Authorize;
use Illuminate\Support\Arr;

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
        $invoice->refuseUnlessCreditable();
        $lines = $request->creditLines();
        $prepared = $prepareCreditNote->handle($invoice, $lines);
        $positions = Arr::sort(array_column($lines, 'line'));

        return response()->json(['data' => [
            'lines' => array_map(
                fn (int $position, array $row): array => ['line' => $position, ...Arr::only($row, ['taxable', 'tax', 'total'])],
                $positions, $prepared->rows,
            ),
            ...$prepared->totals,
        ]]);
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

    #[Authorize('cancel', 'creditNote')]
    public function cancel(
        CancelCreditNoteRequest $request,
        Company $company,
        CreditNote $creditNote,
        CancelCreditNote $cancelCreditNote,
    ): CreditNoteResource {
        /** @var User $user */
        $user = $request->user();

        return new CreditNoteResource($cancelCreditNote->handle($creditNote, $request->validated('reason'), $user));
    }
}
