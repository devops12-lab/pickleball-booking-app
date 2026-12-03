<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Trusted Proxies
    |--------------------------------------------------------------------------
    |
    | Set TRUSTED_PROXIES to "*" (or a comma-separated list of proxy IPs/CIDRs)
    | when running behind Docker Nginx, Cloudflare, or a load balancer so
    | client IPs, rate limiters, and HTTPS scheme detection work accurately.
    |
    */

    'proxies' => env('TRUSTED_PROXIES'),

];
