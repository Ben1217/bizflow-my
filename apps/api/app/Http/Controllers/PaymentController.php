<?php

namespace App\Http\Controllers;

use App\Actions\RecordPayment;
use App\Actions\VoidPayment;
use App\Http\Requests\RecordPaymentRequest;
use App\Http\Resources\InvoiceResource;
use App\Models\Company;
use App\Models\Payment;
use App\Models\SalesDocument;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Authorize;

/**
 * Every answer is the whole invoice, because a payment also changes its balance and status.
 */
class PaymentController extends Controller
{
    #[Authorize('view', 'invoice')]
    #[Authorize('create', Payment::class)]
    public function store(
        RecordPaymentRequest $request,
        Company $company,
        SalesDocument $invoice,
        RecordPayment $recordPayment,
    ): InvoiceResource {
        /** @var User $user */
        $user = $request->user();

        return new InvoiceResource(
            $recordPayment->handle($invoice, $request->payment(), $request->idempotencyKey(), $user),
        );
    }

    #[Authorize('view', 'invoice')]
    #[Authorize('void', 'payment')]
    public function void(
        Request $request,
        Company $company,
        SalesDocument $invoice,
        Payment $payment,
        VoidPayment $voidPayment,
    ): InvoiceResource {
        /** @var User $user */
        $user = $request->user();

        return new InvoiceResource($voidPayment->handle($invoice, $payment, $user));
    }
}
