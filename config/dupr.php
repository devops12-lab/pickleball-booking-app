<?php

return [
    /*
    |--------------------------------------------------------------------------
    | DUPR Integration
    |--------------------------------------------------------------------------
    |
    | Configuration for DUPR (Dynamic Universal Pickleball Rating) integration.
    | When enabled, eligible match results are submitted to DUPR for rating.
    |
    */

    'enabled' => env('DUPR_ENABLED', false),

    'api_key' => env('DUPR_API_KEY'),

    'api_url' => env('DUPR_API_URL', 'https://api.dupr.gg/v1'),

    /*
    | Match formats eligible for DUPR submission.
    | Only matches with these play modes will be submitted.
    */
    'eligible_formats' => ['doubles', 'singles'],

    /*
    | Minimum number of points for a match to be eligible.
    */
    'minimum_points' => 11,

    /*
    | Maximum number of retry attempts for failed submissions.
    */
    'max_retries' => 3,

    /*
    | Delay in seconds between retry attempts (exponential backoff base).
    */
    'retry_delay' => 60,
];
