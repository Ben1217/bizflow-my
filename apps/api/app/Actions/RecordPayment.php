<?php

namespace App\Actions;

use App\Enums\DocumentStatus;
use App\Invoicing\PaymentRefusedException;
use App\Models\AuditLog;
use App\Models\Payment;
use App\Models\SalesDocument;
use App\Models\User;
use BcMath\Number;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Records money received for an issued invoice, never more than what is left to pay.
 *
 * @phpstan-type PaymentInput array{amount: numeric-string, paid_on: string, method: string, reference: ?string}
 */
class RecordPayment
{
    // MySQL cancels one of two transactions that wait for each other, and trying again is then enough.
    private const ATTEMPTS = 3;

    /**
     * @param  PaymentInput  $input
     * @param  string  $key  the same key and details again return the invoice without recording a second payment
     *
     * @throws PaymentRefusedException
     * @throws ValidationException
     */
    public function handle(SalesDocument $document, array $input, string $key, User $user): SalesDocument
    {
        try {
            return $this->recordOnce($document, $input, $key, $user);
        } catch (UniqueConstraintViolationException $exception) {
            // A payment of another invoice took the key at the same moment. Payments of this one wait for each other.
            if (Payment::query()->where('payment_key', $key)->exists()) {
                throw PaymentRefusedException::keyUsed();
            }

            throw $exception;
        }
    }

    /**
     * @param  PaymentInput  $input
     */
    private function recordOnce(SalesDocument $document, array $input, string $key, User $user): SalesDocument
    {
        return DB::transaction(function () use ($document, $input, $key, $user): SalesDocument {
            // Locked before anything else is read, so that of two payments at the same moment the second one sees the
            // first. The payments need no lock of their own, because VoidPayment locks the invoice too.
            $invoice = SalesDocument::query()->lockForUpdate()->findOrFail($document->id);
            if ($invoice->status === DocumentStatus::Draft) {
                throw PaymentRefusedException::notIssued();
            }

            $recorded = Payment::query()->where('payment_key', $key)->first();
            if ($recorded === null) {
                if ($invoice->status === DocumentStatus::Cancelled || $invoice->cancel_requested_at !== null) {
                    throw PaymentRefusedException::cancelled();
                }
                $this->refuseMoreThanBalance($invoice, $input['amount']);
                $this->record($invoice, $input, $key, $user);
            } elseif (! $this->isSame($recorded, $invoice, $input)) {
                throw PaymentRefusedException::keyUsed();
            }

            return $invoice->load(SalesDocument::SHOWN_RELATIONS);
        }, self::ATTEMPTS);
    }

    /**
     * @param  PaymentInput  $input
     */
    private function isSame(Payment $recorded, SalesDocument $invoice, array $input): bool
    {
        return $recorded->sales_document_id === $invoice->id
            && (new Number($recorded->amount))->compare($input['amount']) === 0
            && $recorded->paid_on->toDateString() === $input['paid_on']
            && $recorded->method->value === $input['method']
            && $recorded->reference === $input['reference'];
    }

    /**
     * @param  numeric-string  $amount
     */
    private function refuseMoreThanBalance(SalesDocument $invoice, string $amount): void
    {
        $balance = $invoice->balance()->balance;

        if ((new Number($amount))->compare($balance) > 0) {
            throw ValidationException::withMessages([
                'amount' => "The amount cannot be more than the balance of RM {$balance}.",
            ]);
        }
    }

    /**
     * @param  PaymentInput  $input
     */
    private function record(SalesDocument $invoice, array $input, string $key, User $user): void
    {
        $payment = (new Payment)->forceFill([
            ...$input,
            'sales_document_id' => $invoice->id,
            'payment_key' => $key,
            'created_by' => $user->id,
        ]);
        $payment->save();

        AuditLog::ofPayment('recorded', $payment, $user);
    }
}
