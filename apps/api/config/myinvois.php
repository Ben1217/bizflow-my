<?php

return [

    // LHDN's Identity Service, without a path. Its addresses are at https://sdk.myinvois.hasil.gov.my/faq/
    'identity_url' => env('MYINVOIS_IDENTITY_URL'),

    // The server that takes the documents. In production it has another address than the Identity Service.
    'api_url' => env('MYINVOIS_API_URL'),

    // The cache store for access tokens. All workers must share it, and it must support locks.
    'token_store' => env('MYINVOIS_TOKEN_STORE', 'redis'),

];
