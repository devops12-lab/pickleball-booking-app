<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Functional Brackets & Public Sharing Kill Switch
    |--------------------------------------------------------------------------
    |
    | Defaults to false so deploying this code cannot affect production traffic
    | until explicitly enabled via COURTFLEX_BRACKETS_ENABLED=true.
    |
    */
    'enabled' => (bool) env('COURTFLEX_BRACKETS_ENABLED', false),

    /*
    |--------------------------------------------------------------------------
    | Public Frontend Base URL for Share Links & Open Graph Tags
    |--------------------------------------------------------------------------
    */
    'public_url' => rtrim((string) env('FRONTEND_URL', env('APP_URL', 'http://localhost:5174')), '/'),
];
