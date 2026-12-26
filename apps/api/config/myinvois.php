<?php

return [

    // LHDN's Identity Service, without a path. Its addresses are at https://sdk.myinvois.hasil.gov.my/faq/
    'identity_url' => env('MYINVOIS_IDENTITY_URL'),

    // The cache store for access tokens. All workers must share it, and it must support locks.
    'token_store' => env('MYINVOIS_TOKEN_STORE', 'redis'),

];
