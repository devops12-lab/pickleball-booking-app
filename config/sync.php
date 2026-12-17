<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Offline-First Sync Feature Flag (Production Kill Switch)
    |--------------------------------------------------------------------------
    |
    | Defaults to false so deploying this code cannot affect production traffic
    | or database writes until explicitly enabled via COURTFLEX_SYNC_ENABLED.
    |
    */
    'enabled' => (bool) env('COURTFLEX_SYNC_ENABLED', false),

    /*
    |--------------------------------------------------------------------------
    | Change Tracking Flag
    |--------------------------------------------------------------------------
    |
    | Controls whether domain mutations append rows to sync_change_logs.
    | Defaults to the main sync flag so disabled environments incur zero writes.
    |
    */
    'tracking_enabled' => (bool) env('COURTFLEX_SYNC_TRACKING_ENABLED', env('COURTFLEX_SYNC_ENABLED', false)),

    /*
    |--------------------------------------------------------------------------
    | API & Client Compatibility Metadata
    |--------------------------------------------------------------------------
    */
    'api_version' => '1.0',
    'min_client_version' => env('COURTFLEX_SYNC_MIN_CLIENT_VERSION', '1.0.0'),

    /*
    |--------------------------------------------------------------------------
    | Batch, Pull & Bootstrap Limits
    |--------------------------------------------------------------------------
    */
    'max_push_batch_size' => (int) env('COURTFLEX_SYNC_MAX_PUSH_BATCH', 50),
    'default_pull_limit' => (int) env('COURTFLEX_SYNC_PULL_LIMIT', 100),
    'max_pull_limit' => (int) env('COURTFLEX_SYNC_MAX_PULL_LIMIT', 250),

    'bootstrap_windows' => [
        'bookings_past_days' => 30,
        'bookings_future_days' => 90,
        'open_play_past_days' => 14,
        'open_play_future_days' => 45,
        'matches_limit' => 50,
        'rankings_limit' => 100,
        'payments_limit' => 50,
    ],
];
