<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Audit Log Pruning
    |--------------------------------------------------------------------------
    |
    | Automatically prune audit_logs records older than retention_days via
    | Laravel's daily `model:prune` schedule (runs after the 02:00 AM daily
    | database backup so expiring entries are captured in backup archives).
    |
    */

    'prune_enabled' => (bool) env('AUDIT_LOG_PRUNE_ENABLED', true),

    'retention_days' => max(1, (int) env('AUDIT_LOG_RETENTION_DAYS', 90)),

];
