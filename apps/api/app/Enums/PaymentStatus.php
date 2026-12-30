<?php

namespace App\Enums;

enum PaymentStatus: string
{
    case Unpaid = 'unpaid';
    case Partial = 'partial';
    case Paid = 'paid';
    // Nothing was paid, because credit notes cover all of it.
    case Credited = 'credited';
    // More was paid than is owed after the credit notes.
    case RefundDue = 'refund_due';
}
