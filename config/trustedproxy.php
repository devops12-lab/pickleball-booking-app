<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Trusted Reverse Proxies
    |--------------------------------------------------------------------------
    |
    | Set TRUSTED_PROXIES=* when running behind Nginx Proxy Manager, Docker
    | Nginx, or Cloudflare, or restrict to comma-separated proxy CIDRs.
    |
    */

    'proxies' => env('TRUSTED_PROXIES'),

];
