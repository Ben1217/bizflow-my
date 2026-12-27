<?php

return [

    // LHDN's Identity Service, without a path. Its addresses are at https://sdk.myinvois.hasil.gov.my/faq/
    'identity_url' => env('MYINVOIS_IDENTITY_URL'),

    // The server that takes the documents. In production it has another address than the Identity Service.
    'api_url' => env('MYINVOIS_API_URL'),

    // LHDN's website, where the QR code of an invoice leads. It is never the address of the API:
    // sandbox https://preprod.myinvois.hasil.gov.my, production https://myinvois.hasil.gov.my
    'portal_url' => env('MYINVOIS_PORTAL_URL'),

    // The cache store for access tokens. All workers must share it, and it must support locks.
    'token_store' => env('MYINVOIS_TOKEN_STORE', 'redis'),

];
