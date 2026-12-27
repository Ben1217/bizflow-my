<?php

return [

    // Invoice numbers start with it, such as INV-000001. A database that was reset counts from 1 again, so it needs a new
    // prefix when LHDN already has invoices of the old one.
    'number_prefix' => env('INVOICE_NUMBER_PREFIX', 'INV'),

];
