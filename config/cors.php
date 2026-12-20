<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Cross-Origin Resource Sharing (CORS) Configuration
    |--------------------------------------------------------------------------
    |
    | Here you may configure your settings for cross-origin resource sharing
    | or "CORS". This determines what cross-origin operations may execute
    | in web browsers. You are free to adjust these settings as needed.
    |
    | To learn more: https://developer.mozilla.org/en-US/docs/Web/HTTP/CORS
    |
    */

    'paths' => [
        'api/*',
        'sanctum/csrf-cookie',
        'up',
    ],

    'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],

    'allowed_origins' => (static function (): array {
        $origins = array_values(array_filter(array_map(
            static fn (string $origin): string => rtrim(trim($origin), '/'),
            explode(',', (string) env('FRONTEND_ALLOWED_ORIGINS', 'http://localhost:5174,http://127.0.0.1:5174,http://localhost:5173,http://127.0.0.1:5173,http://localhost:3000'))
        )));

        // The SPA origin in FRONTEND_URL must always be allowed, so a deployment
        // that sets only FRONTEND_URL cannot fail every credentialed request.
        $frontendUrl = rtrim(trim((string) env('FRONTEND_URL', '')), '/');

        if ($frontendUrl !== '') {
            $origins[] = $frontendUrl;
        }

        return array_values(array_unique($origins));
    })(),

    'allowed_origins_patterns' => array_values(array_filter(array_map(
        fn (string $pattern) => trim($pattern),
        explode(',', env('FRONTEND_ALLOWED_ORIGIN_PATTERNS', ''))
    ))),

    'allowed_headers' => [
        'Accept',
        'Authorization',
        'Content-Type',
        'Origin',
        'X-Requested-With',
        'X-XSRF-TOKEN',
        'X-CSRF-TOKEN',
        'X-Tenant-ID',
    ],

    'exposed_headers' => [
        'Authorization',
        'X-Tenant-ID',
    ],

    'max_age' => (int) env('CORS_MAX_AGE', 86400),

    'supports_credentials' => (bool) env('CORS_SUPPORTS_CREDENTIALS', true),

];
