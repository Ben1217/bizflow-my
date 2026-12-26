<?php

namespace App\Invoicing;

use App\Enums\PaymentStatus;
use BcMath\Number;

/**
 * How much of an issued invoice is paid. It is worked out every time and never saved, so it always fits the payments.
 */
final readonly class InvoiceBalance
{
    public Number $balance;

    public function __construct(Number $totalPayable, public Number $amountPaid)
    {
        $this->balance = $totalPayable->sub($amountPaid);
    }

    public function status(): PaymentStatus
    {
        return match (true) {
            // Also an invoice of RM 0.00, because there is nothing left to pay.
            $this->balance->compare(0) <= 0 => PaymentStatus::Paid,
            $this->amountPaid->compare(0) === 0 => PaymentStatus::Unpaid,
            default => PaymentStatus::Partial,
        };
    }
}
