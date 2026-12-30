<?php

return [

    // Invoice numbers start with it, such as INV-000001. A database that was reset counts from 1 again, so it needs a new
    // prefix when LHDN already has invoices of the old one.
    'number_prefix' => env('INVOICE_NUMBER_PREFIX', 'INV'),

    // The same for credit notes, such as CN-000001. It must differ from the one of invoices.
    'credit_note_number_prefix' => env('CREDIT_NOTE_NUMBER_PREFIX', 'CN'),

];
