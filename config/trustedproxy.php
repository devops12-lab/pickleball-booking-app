<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Trusted Reverse Proxies
    |--------------------------------------------------------------------------
    |
    | Comma-separated addresses or ranges of every proxy in front of the app.
    | With "*" only the last proxy is trusted, so behind two or more every
    | visitor looks like the same address and shares one rate limit.
    |
    */

    'proxies' => env('TRUSTED_PROXIES'),

];
