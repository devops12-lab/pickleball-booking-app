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
    /*
    | How long one device holds an open play session or tournament for offline
    | running before the hold lapses (renewed each time the event is prepared).
    */
    'event_hold_hours' => (int) env('COURTFLEX_SYNC_EVENT_HOLD_HOURS', 24),

    'max_push_batch_size' => (int) env('COURTFLEX_SYNC_MAX_PUSH_BATCH', 50),

    // The largest single change a device may send (its JSON size in bytes).
    'max_operation_bytes' => (int) env('COURTFLEX_SYNC_MAX_OPERATION_BYTES', 16384),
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

    /*
    |--------------------------------------------------------------------------
    | Tombstone & Change Log Retention
    |--------------------------------------------------------------------------
    |
    | Devices whose cursor is older than the earliest retained change log entry
    | are instructed to perform a clean re-bootstrap so deletions are never missed.
    |
    */
    'change_log_retention_days' => (int) env('COURTFLEX_SYNC_CHANGE_LOG_RETENTION_DAYS', 30),

    /*
    |--------------------------------------------------------------------------
    | Offline Attachment Uploads
    |--------------------------------------------------------------------------
    */
    'uploads' => [
        'disk' => env('COURTFLEX_SYNC_UPLOAD_DISK', 'public'),
        'max_file_size_kb' => (int) env('COURTFLEX_SYNC_MAX_UPLOAD_KB', 5120),
        'allowed_mimes' => ['jpg', 'jpeg', 'png', 'webp', 'pdf'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Offline Session Policy
    |--------------------------------------------------------------------------
    */
    'offline_session_ttl_hours' => (int) env('COURTFLEX_OFFLINE_SESSION_TTL_HOURS', 72),
];
