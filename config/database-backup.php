<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Database Backup & Restore
    |--------------------------------------------------------------------------
    |
    | Backups are written through Laravel's filesystem. The default "local"
    | disk is rooted at storage/app/private, so the configured path below
    | resolves to storage/app/private/database-backups — never a public disk.
    |
    */

    'enabled' => (bool) env('DB_BACKUP_ENABLED', true),

    'disk' => env('DB_BACKUP_DISK', 'local'),

    'path' => trim((string) env('DB_BACKUP_PATH', 'database-backups'), '/'),

    /*
    | Native utilities write to a local temporary file first. When the target
    | disk is local the dump is written straight to its final location.
    */
    'temporary_path' => trim((string) env('DB_BACKUP_TEMP_PATH', 'database-backups-tmp'), '/'),

    /*
    | Scratch directory used by the PHP process itself while spawning
    | mysqldump / pg_dump / mysql / sqlite3. Symfony's process pipes create
    | temporary files in sys_get_temp_dir(), which on some Windows setups
    | resolves to an unwritable C:\WINDOWS — set DB_BACKUP_PROCESS_TEMP_DIR
    | to a writable path there. Defaults to the storage framework cache.
    */
    'process_temp_dir' => env('DB_BACKUP_PROCESS_TEMP_DIR'),

    'binaries' => [
        'mysqldump' => env('DB_BACKUP_MYSQL_DUMP_PATH', 'mysqldump'),
        'mysql' => env('DB_BACKUP_MYSQL_CLIENT_PATH', 'mysql'),
        'pg_dump' => env('DB_BACKUP_PG_DUMP_PATH', 'pg_dump'),
        'psql' => env('DB_BACKUP_PSQL_PATH', 'psql'),
        'sqlite3' => env('DB_BACKUP_SQLITE3_PATH', 'sqlite3'),
    ],

    /*
    | Maximum accepted upload size in kilobytes (51200 KB = 50 MB).
    */
    'max_upload_size' => (int) env('DB_BACKUP_MAX_UPLOAD_SIZE', 51200),

    'allowed_extensions' => ['sql'],

    'queue' => env('DB_BACKUP_QUEUE', 'database-backups'),

    /*
    | Execute admin-triggered manual backups and restores immediately within the
    | HTTP request instead of waiting for the background queue worker. Set to
    | false via DB_BACKUP_SYNC=false if your database grows too large for a
    | single web request.
    */
    'execute_synchronously' => (bool) env('DB_BACKUP_SYNC', true),

    'timeouts' => [
        'backup' => (int) env('DB_BACKUP_TIMEOUT', 3600),
        'restore' => (int) env('DB_BACKUP_RESTORE_TIMEOUT', 3600),
    ],

    /*
    | A backup still marked "processing" after this many minutes was left
    | behind by a worker that stopped mid-run, so `backups:sweep` fails it
    | instead of leaving it hanging in the admin list. Keep this above the
    | queue worker's --timeout (3720s = 62 minutes).
    */
    'sweep_after_minutes' => (int) env('DB_BACKUP_SWEEP_AFTER_MINUTES', 90),

    /*
    | Locks are used to prevent two backups (or two restores) from running at
    | the same time. The TTL is in seconds and must exceed the operation
    | timeout so a crashed worker cannot deadlock the feature forever.
    */
    'locks' => [
        'backup_ttl' => (int) env('DB_BACKUP_LOCK_TTL', 7200),
        'restore_ttl' => (int) env('DB_BACKUP_RESTORE_LOCK_TTL', 7200),
    ],

    'restore' => [
        'enabled' => (bool) env('DB_BACKUP_RESTORE_ENABLED', true),

        /*
        | Take a manual backup before restoring so an accidental restore can
        | still be reversed. A failed safety backup is recorded but does not
        | block the restore unless "require_safety_backup" is true.
        */
        'safety_backup' => (bool) env('DB_BACKUP_RESTORE_SAFETY_BACKUP', true),
        'require_safety_backup' => (bool) env('DB_BACKUP_RESTORE_REQUIRE_SAFETY_BACKUP', false),
        'maintenance_mode' => (bool) env('DB_BACKUP_RESTORE_MAINTENANCE_MODE', false),
    ],

    'schedules' => [
        'daily' => [
            'enabled' => (bool) env('DB_BACKUP_DAILY_ENABLED', true),
            'time' => env('DB_BACKUP_DAILY_TIME', '02:00'),
            'retention' => (int) env('DB_BACKUP_DAILY_RETENTION', 7),
        ],
        'weekly' => [
            'enabled' => (bool) env('DB_BACKUP_WEEKLY_ENABLED', true),
            'time' => env('DB_BACKUP_WEEKLY_TIME', '02:00'),
            // Accepts 0-6 (0 = Sunday) or a day name such as "sunday".
            'day_of_week' => env('DB_BACKUP_WEEKLY_DAY', 0),
            'retention' => (int) env('DB_BACKUP_WEEKLY_RETENTION', 4),
        ],
        'monthly' => [
            'enabled' => (bool) env('DB_BACKUP_MONTHLY_ENABLED', true),
            'time' => env('DB_BACKUP_MONTHLY_TIME', '02:00'),
            'day_of_month' => (int) env('DB_BACKUP_MONTHLY_DAY', 1),
            'retention' => (int) env('DB_BACKUP_MONTHLY_RETENTION', 12),
        ],
        'yearly' => [
            'enabled' => (bool) env('DB_BACKUP_YEARLY_ENABLED', true),
            'time' => env('DB_BACKUP_YEARLY_TIME', '02:00'),
            'month_of_year' => (int) env('DB_BACKUP_YEARLY_MONTH', 1),
            'day_of_month' => (int) env('DB_BACKUP_YEARLY_DAY', 1),
            'retention' => (int) env('DB_BACKUP_YEARLY_RETENTION', 5),
        ],
    ],

    'timezone' => env('DB_BACKUP_TIMEZONE', 'Asia/Manila'),

    'notifications' => [
        'email' => env('DB_BACKUP_NOTIFICATION_EMAIL'),
        'weekly_report_enabled' => (bool) env('DB_BACKUP_WEEKLY_REPORT_ENABLED', true),
        // 0 = Sunday .. 6 = Saturday (default: Monday 08:00 in backup timezone)
        'weekly_report_day' => (int) env('DB_BACKUP_WEEKLY_REPORT_DAY', 1),
        'weekly_report_time' => env('DB_BACKUP_WEEKLY_REPORT_TIME', '08:00'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Telegram Bot Storage & Remote Control
    |--------------------------------------------------------------------------
    |
    | Mirrors completed backups as gzipped (.sql.gz) archives to a private
    | Telegram chat or channel and lets allowlisted administrators trigger
    | daily, weekly, monthly, yearly, or manual backups directly from Telegram.
    |
    */
    'telegram' => [
        'enabled' => (bool) env('TELEGRAM_BACKUP_ENABLED', false),
        'bot_token' => env('TELEGRAM_BACKUP_BOT_TOKEN'),
        'chat_id' => env('TELEGRAM_BACKUP_CHAT_ID'),
        'topic_ids' => [
            'manual' => env('TELEGRAM_BACKUP_TOPIC_MANUAL'),
            'daily' => env('TELEGRAM_BACKUP_TOPIC_DAILY'),
            'weekly' => env('TELEGRAM_BACKUP_TOPIC_WEEKLY'),
            'monthly' => env('TELEGRAM_BACKUP_TOPIC_MONTHLY'),
            'yearly' => env('TELEGRAM_BACKUP_TOPIC_YEARLY'),
        ],
        'allowed_user_ids' => array_values(array_filter(
            array_map('trim', explode(',', (string) env('TELEGRAM_BACKUP_ALLOWED_USER_IDS', ''))),
            static fn (string $id): bool => $id !== '' && ctype_digit($id)
        )),
        'allowed_chat_ids' => array_values(array_filter(
            array_map('trim', explode(',', (string) env('TELEGRAM_BACKUP_ALLOWED_CHAT_IDS', ''))),
            static fn (string $id): bool => $id !== '' && preg_match('/^-?\d+$/', $id) === 1
        )),
        'webhook_secret' => env('TELEGRAM_BACKUP_WEBHOOK_SECRET'),
        'api_base_url' => rtrim((string) env('TELEGRAM_BACKUP_API_BASE_URL', 'https://api.telegram.org'), '/'),
        'auto_upload' => (bool) env('TELEGRAM_BACKUP_AUTO_UPLOAD', true),
        'notify_on_failure' => (bool) env('TELEGRAM_BACKUP_NOTIFY_ON_FAILURE', true),
        'compression_level' => max(1, min(9, (int) env('TELEGRAM_BACKUP_GZIP_LEVEL', 6))),
        'max_part_bytes' => max(1024, (int) env('TELEGRAM_BACKUP_MAX_PART_BYTES', 45 * 1024 * 1024)),
        'http_timeout' => max(10, (int) env('TELEGRAM_BACKUP_HTTP_TIMEOUT', 300)),
    ],

];
