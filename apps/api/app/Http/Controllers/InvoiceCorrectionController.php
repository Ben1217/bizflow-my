<?php

namespace App\Http\Controllers;

use App\Actions\CorrectInvoice;
use App\Http\Requests\CorrectInvoiceRequest;
use App\Http\Requests\PreviewCorrectionRequest;
use App\Http\Resources\InvoiceResource;
use App\Invoicing\CorrectionPreview;
use App\Models\Company;
use App\Models\SalesDocument;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Attributes\Controllers\Authorize;

class InvoiceCorrectionController extends Controller
{
    #[Authorize('correct', 'invoice')]
    public function preview(
        PreviewCorrectionRequest $request,
        Company $company,
        SalesDocument $invoice,
        CorrectionPreview $correctionPreview,
    ): JsonResponse {
        return response()->json([
            'data' => $correctionPreview->handle($invoice, $request->integer('version'), $request->correction()),
        ]);
    }

    #[Authorize('correct', 'invoice')]
    public function store(
        CorrectInvoiceRequest $request,
        Company $company,
        SalesDocument $invoice,
        CorrectInvoice $correctInvoice,
    ): InvoiceResource {
        /** @var User $user */
        $user = $request->user();

        return new InvoiceResource($correctInvoice->handle(
            $invoice, $request->integer('version'), $request->idempotencyKey(), $request->correction(), $user,
        ));
    }
}
