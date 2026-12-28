<?php

return [
    /*
    |--------------------------------------------------------------------------
    | DUPR Integration
    |--------------------------------------------------------------------------
    |
    | Sends eligible match results to DUPR (Dynamic Universal Pickleball Rating).
    |
    | Off: CourtFlex has no official DUPR API access yet. Turning it on needs a
    | partner key and address from DUPR, and the requests in DuprService checked
    | against DUPR's documentation.
    |
    */

    'enabled' => env('DUPR_ENABLED', false),

    'api_key' => env('DUPR_API_KEY'),

    'api_url' => env('DUPR_API_URL'),

    /*
    | Match formats eligible for DUPR submission.
    | Only matches with these play modes will be submitted.
    */
    'eligible_formats' => ['doubles', 'singles'],

    /*
    | Maximum number of retry attempts for failed submissions.
    */
    'max_retries' => 3,

    /*
    | Delay in seconds between retry attempts (exponential backoff base).
    */
    'retry_delay' => 60,
];
