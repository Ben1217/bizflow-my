<?php

namespace App\Invoicing;

use App\Enums\PaymentStatus;
use BcMath\Number;

/**
 * How much of an issued invoice is paid, credited and debited. It is worked out every time and never saved, so it always fits the
 * payments and notes.
 */
final readonly class InvoiceBalance
{
    // What is left to pay, never below zero.
    public Number $balance;

    // What was paid too much, never below zero.
    public Number $refundDue;

    public function __construct(Number $totalPayable, public Number $amountPaid, public Number $amountCredited, public Number $amountDebited)
    {
        $left = $totalPayable->add($amountDebited)->sub($amountCredited)->sub($amountPaid);
        $nothing = $left->sub($left);
        $isOverpaid = $left->compare(0) < 0;

        $this->balance = $isOverpaid ? $nothing : $left;
        $this->refundDue = $isOverpaid ? $left->mul(-1) : $nothing;
    }

    public function status(): PaymentStatus
    {
        $isUnpaid = $this->amountPaid->compare(0) === 0;

        return match (true) {
            $this->refundDue->compare(0) > 0 => PaymentStatus::RefundDue,
            $this->balance->compare(0) > 0 => $isUnpaid ? PaymentStatus::Unpaid : PaymentStatus::Partial,
            $isUnpaid && $this->amountCredited->compare(0) > 0 => PaymentStatus::Credited,
            // Also an invoice of RM 0.00, because there is nothing left to pay.
            default => PaymentStatus::Paid,
        };
    }
}
