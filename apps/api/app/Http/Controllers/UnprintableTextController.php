<?php

namespace App\Http\Controllers;

use App\Enums\DocumentStatus;
use App\Invoicing\UnprintableText;
use App\Models\Company;
use App\Models\SalesDocument;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Routing\Attributes\Controllers\Authorize;

class UnprintableTextController extends Controller
{
    #[Authorize('view', 'invoice')]
    public function __invoke(Company $company, SalesDocument $invoice, UnprintableText $unprintableText): JsonResponse
    {
        abort_if(
            $invoice->status !== DocumentStatus::Draft,
            Response::HTTP_CONFLICT,
            'This invoice is already issued.',
        );

        return response()->json(['data' => $unprintableText->handle($invoice->load(['customer', 'lines']), $company)]);
    }
}
