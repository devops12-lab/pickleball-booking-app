<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Mailer
    |--------------------------------------------------------------------------
    |
    | This option controls the default mailer that is used to send all email
    | messages unless another mailer is explicitly specified when sending
    | the message. By default, CourtFlex uses the failover transport so
    | outbound mail automatically falls back from Mailtrap to Mailjet.
    |
    */

    'default' => env('MAIL_MAILER', 'failover'),

    /*
    |--------------------------------------------------------------------------
    | Mail Queue Name
    |--------------------------------------------------------------------------
    |
    | The queue name used by queued transactional mail jobs. Defaults to the
    | standard "default" queue consumed by the application queue workers.
    |
    */

    'queue' => env('MAIL_QUEUE', 'default'),

    /*
    |--------------------------------------------------------------------------
    | Mailer Configurations
    |--------------------------------------------------------------------------
    |
    | Here you may configure all of the mailers used by your application plus
    | their respective settings. Existing Laravel mailers are preserved, and
    | dedicated Mailtrap and Mailjet SMTP transports are defined for failover.
    |
    | Supported: "smtp", "sendmail", "mailgun", "ses", "ses-v2",
    |            "postmark", "resend", "log", "array",
    |            "failover", "roundrobin"
    |
    */

    'mailers' => [

        'mailtrap' => [
            'transport' => 'smtp',
            'scheme' => 'smtp',
            'host' => env('MAILTRAP_HOST', 'live.smtp.mailtrap.io'),
            'port' => (int) env('MAILTRAP_PORT', 587),
            'username' => env('MAILTRAP_USERNAME'),
            'password' => env('MAILTRAP_PASSWORD'),
            'auto_tls' => true,
            'require_tls' => true,
            'timeout' => (int) env('MAIL_SMTP_TIMEOUT', 15),
            'local_domain' => env('MAIL_EHLO_DOMAIN', parse_url((string) env('APP_URL', 'http://localhost'), PHP_URL_HOST)),
            'requires_credentials' => true,
        ],

        'mailjet' => [
            'transport' => 'smtp',
            'scheme' => 'smtp',
            'host' => env('MAILJET_HOST', 'in-v3.mailjet.com'),
            'port' => (int) env('MAILJET_PORT', 587),
            'username' => env('MAILJET_USERNAME'),
            'password' => env('MAILJET_PASSWORD'),
            'auto_tls' => true,
            'require_tls' => true,
            'timeout' => (int) env('MAIL_SMTP_TIMEOUT', 15),
            'local_domain' => env('MAIL_EHLO_DOMAIN', parse_url((string) env('APP_URL', 'http://localhost'), PHP_URL_HOST)),
            'requires_credentials' => true,
        ],

        'smtp' => [
            'transport' => 'smtp',
            'scheme' => env('MAIL_SCHEME'),
            'url' => env('MAIL_URL'),
            'host' => env('MAIL_HOST', '127.0.0.1'),
            'port' => (int) env('MAIL_PORT', 2525),
            'username' => env('MAIL_USERNAME'),
            'password' => env('MAIL_PASSWORD'),
            'timeout' => (int) env('MAIL_SMTP_TIMEOUT', 15),
            'local_domain' => env('MAIL_EHLO_DOMAIN', parse_url((string) env('APP_URL', 'http://localhost'), PHP_URL_HOST)),
        ],

        'ses' => [
            'transport' => 'ses',
        ],

        'postmark' => [
            'transport' => 'postmark',
            // 'message_stream_id' => env('POSTMARK_MESSAGE_STREAM_ID'),
            // 'client' => [
            //     'timeout' => 5,
            // ],
        ],

        'resend' => [
            'transport' => 'resend',
        ],

        'sendmail' => [
            'transport' => 'sendmail',
            'path' => env('MAIL_SENDMAIL_PATH', '/usr/sbin/sendmail -bs -i'),
        ],

        'log' => [
            'transport' => 'log',
            'channel' => env('MAIL_LOG_CHANNEL'),
        ],

        'array' => [
            'transport' => 'array',
        ],

        'failover' => [
            'transport' => 'failover',
            'mailers' => array_values(array_filter(array_map(
                static fn (string $mailer): string => trim($mailer),
                explode(',', (string) env('MAIL_FAILOVER_ORDER', 'mailtrap,mailjet')),
            ))),
            'retry_after' => (int) env('MAIL_FAILOVER_RETRY_AFTER', 60),
        ],

        'roundrobin' => [
            'transport' => 'roundrobin',
            'mailers' => [
                'ses',
                'postmark',
            ],
            'retry_after' => 60,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Failover Health Monitoring & Delivery Logging
    |--------------------------------------------------------------------------
    |
    | Controls provider circuit-breaker cooldowns, delivery log persistence,
    | and duplicate-delivery protection on ambiguous post-DATA SMTP timeouts.
    |
    */

    'failover_monitoring' => [
        'health_enabled' => filter_var(env('MAIL_FAILOVER_HEALTH_ENABLED', true), FILTER_VALIDATE_BOOL),
        'failure_threshold' => max(1, (int) env('MAIL_FAILOVER_FAILURE_THRESHOLD', 3)),
        'cooldown_seconds' => max(10, (int) env('MAIL_FAILOVER_COOLDOWN_SECONDS', 180)),
        'quota_cooldown_seconds' => max(30, (int) env('MAIL_FAILOVER_QUOTA_COOLDOWN_SECONDS', 900)),
        'persist_logs' => filter_var(env('MAIL_FAILOVER_PERSIST_LOGS', true), FILTER_VALIDATE_BOOL),
        'log_channel' => env('MAIL_FAILOVER_LOG_CHANNEL', env('LOG_CHANNEL', 'stack')),
        'failover_on_ambiguous_timeout' => filter_var(env('MAIL_FAILOVER_ON_AMBIGUOUS_TIMEOUT', false), FILTER_VALIDATE_BOOL),
    ],

    /*
    |--------------------------------------------------------------------------
    | Global "From" Address
    |--------------------------------------------------------------------------
    |
    | You may wish for all emails sent by your application to be sent from
    | the same address. Here you may specify a name and address that is
    | used globally for all emails that are sent by your application.
    |
    */

    'from' => [
        'address' => env('MAIL_FROM_ADDRESS', 'support@courtflex.online'),
        'name' => env('MAIL_FROM_NAME', env('APP_NAME', 'Laravel')),
    ],

];
