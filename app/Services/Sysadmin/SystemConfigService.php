<?php

namespace App\Services\Sysadmin;

use App\Models\PlatformSetting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Schema;
use Throwable;

class SystemConfigService
{
    public const CACHE_KEY = 'sysadmin:runtime_overrides';

    public const KEY_PREFIX = 'sysadmin_cfg:';

    /**
     * Schema of all editable operational settings:
     * key => [type, config_path, secret, section, transform]
     *
     * @var array<string, array{type: string, config: string, secret: bool, section: string}>
     */
    public const SCHEMA = [
        // 1. General, Security & Docs
        'app_name' => ['type' => 'string', 'config' => 'app.name', 'secret' => false, 'section' => 'general'],
        'app_url' => ['type' => 'string', 'config' => 'app.url', 'secret' => false, 'section' => 'general'],
        'frontend_url' => ['type' => 'string', 'config' => 'app.frontend_url', 'secret' => false, 'section' => 'general'],
        'app_timezone' => ['type' => 'string', 'config' => 'app.timezone', 'secret' => false, 'section' => 'general'],
        'trusted_proxies' => ['type' => 'string', 'config' => 'trustedproxy.proxies', 'secret' => false, 'section' => 'general'],
        'api_docs_enabled' => ['type' => 'boolean', 'config' => 'api-docs.enabled', 'secret' => false, 'section' => 'general'],
        'data_model_docs_enabled' => ['type' => 'boolean', 'config' => 'data-model-docs.enabled', 'secret' => false, 'section' => 'general'],
        'workflow_docs_enabled' => ['type' => 'boolean', 'config' => 'workflow-docs.enabled', 'secret' => false, 'section' => 'general'],
        'google_auth_enabled' => ['type' => 'boolean', 'config' => 'services.google.enabled', 'secret' => false, 'section' => 'general'],
        'maintenance_mode' => ['type' => 'boolean', 'config' => 'app.maintenance_flag', 'secret' => false, 'section' => 'general'],

        // 2. CORS, Sanctum & Sessions
        'frontend_allowed_origins' => ['type' => 'csv', 'config' => 'cors.allowed_origins', 'secret' => false, 'section' => 'cors_session'],
        'sanctum_stateful_domains' => ['type' => 'csv', 'config' => 'sanctum.stateful', 'secret' => false, 'section' => 'cors_session'],
        'sanctum_expiration' => ['type' => 'integer', 'config' => 'sanctum.expiration', 'secret' => false, 'section' => 'cors_session'],
        'cors_supports_credentials' => ['type' => 'boolean', 'config' => 'cors.supports_credentials', 'secret' => false, 'section' => 'cors_session'],
        'cors_max_age' => ['type' => 'integer', 'config' => 'cors.max_age', 'secret' => false, 'section' => 'cors_session'],
        'session_lifetime' => ['type' => 'integer', 'config' => 'session.lifetime', 'secret' => false, 'section' => 'cors_session'],
        'session_domain' => ['type' => 'nullable_string', 'config' => 'session.domain', 'secret' => false, 'section' => 'cors_session'],
        'session_secure_cookie' => ['type' => 'boolean', 'config' => 'session.secure', 'secret' => false, 'section' => 'cors_session'],
        'session_encrypt' => ['type' => 'boolean', 'config' => 'session.encrypt', 'secret' => false, 'section' => 'cors_session'],
        'session_same_site' => ['type' => 'string', 'config' => 'session.same_site', 'secret' => false, 'section' => 'cors_session'],

        // 3. Database Backups & Weekly Reports
        'backup_enabled' => ['type' => 'boolean', 'config' => 'database-backup.enabled', 'secret' => false, 'section' => 'backups'],
        'backup_execute_synchronously' => ['type' => 'boolean', 'config' => 'database-backup.execute_synchronously', 'secret' => false, 'section' => 'backups'],
        'backup_timezone' => ['type' => 'string', 'config' => 'database-backup.timezone', 'secret' => false, 'section' => 'backups'],
        'backup_max_upload_size' => ['type' => 'integer', 'config' => 'database-backup.max_upload_size', 'secret' => false, 'section' => 'backups'],
        'backup_restore_enabled' => ['type' => 'boolean', 'config' => 'database-backup.restore.enabled', 'secret' => false, 'section' => 'backups'],
        'backup_restore_safety_backup' => ['type' => 'boolean', 'config' => 'database-backup.restore.safety_backup', 'secret' => false, 'section' => 'backups'],
        'backup_restore_require_safety_backup' => ['type' => 'boolean', 'config' => 'database-backup.restore.require_safety_backup', 'secret' => false, 'section' => 'backups'],
        'backup_restore_maintenance_mode' => ['type' => 'boolean', 'config' => 'database-backup.restore.maintenance_mode', 'secret' => false, 'section' => 'backups'],
        'backup_notification_email' => ['type' => 'nullable_string', 'config' => 'database-backup.notifications.email', 'secret' => false, 'section' => 'backups'],
        'backup_weekly_report_enabled' => ['type' => 'boolean', 'config' => 'database-backup.notifications.weekly_report_enabled', 'secret' => false, 'section' => 'backups'],
        'backup_weekly_report_day' => ['type' => 'integer', 'config' => 'database-backup.notifications.weekly_report_day', 'secret' => false, 'section' => 'backups'],
        'backup_weekly_report_time' => ['type' => 'string', 'config' => 'database-backup.notifications.weekly_report_time', 'secret' => false, 'section' => 'backups'],

        // 4. Telegram Backup Bot
        'telegram_backup_enabled' => ['type' => 'boolean', 'config' => 'database-backup.telegram.enabled', 'secret' => false, 'section' => 'telegram'],
        'telegram_backup_auto_upload' => ['type' => 'boolean', 'config' => 'database-backup.telegram.auto_upload', 'secret' => false, 'section' => 'telegram'],
        'telegram_backup_notify_on_failure' => ['type' => 'boolean', 'config' => 'database-backup.telegram.notify_on_failure', 'secret' => false, 'section' => 'telegram'],
        'telegram_backup_chat_id' => ['type' => 'nullable_string', 'config' => 'database-backup.telegram.chat_id', 'secret' => false, 'section' => 'telegram'],
        'telegram_backup_allowed_user_ids' => ['type' => 'csv', 'config' => 'database-backup.telegram.allowed_user_ids', 'secret' => false, 'section' => 'telegram'],
        'telegram_backup_allowed_chat_ids' => ['type' => 'csv', 'config' => 'database-backup.telegram.allowed_chat_ids', 'secret' => false, 'section' => 'telegram'],
        'telegram_backup_bot_token' => ['type' => 'secret', 'config' => 'database-backup.telegram.bot_token', 'secret' => true, 'section' => 'telegram'],
        'telegram_backup_webhook_secret' => ['type' => 'secret', 'config' => 'database-backup.telegram.webhook_secret', 'secret' => true, 'section' => 'telegram'],

        // 5. Mail & SMTP Failover
        'mail_default' => ['type' => 'string', 'config' => 'mail.default', 'secret' => false, 'section' => 'mail'],
        'mail_from_address' => ['type' => 'string', 'config' => 'mail.from.address', 'secret' => false, 'section' => 'mail'],
        'mail_from_name' => ['type' => 'string', 'config' => 'mail.from.name', 'secret' => false, 'section' => 'mail'],
        'mail_failover_order' => ['type' => 'csv', 'config' => 'mail.mailers.failover.mailers', 'secret' => false, 'section' => 'mail'],
        'mailtrap_host' => ['type' => 'string', 'config' => 'mail.mailers.mailtrap.host', 'secret' => false, 'section' => 'mail'],
        'mailtrap_port' => ['type' => 'integer', 'config' => 'mail.mailers.mailtrap.port', 'secret' => false, 'section' => 'mail'],
        'mailtrap_username' => ['type' => 'nullable_string', 'config' => 'mail.mailers.mailtrap.username', 'secret' => false, 'section' => 'mail'],
        'mailtrap_password' => ['type' => 'secret', 'config' => 'mail.mailers.mailtrap.password', 'secret' => true, 'section' => 'mail'],
        'mailjet_host' => ['type' => 'string', 'config' => 'mail.mailers.mailjet.host', 'secret' => false, 'section' => 'mail'],
        'mailjet_port' => ['type' => 'integer', 'config' => 'mail.mailers.mailjet.port', 'secret' => false, 'section' => 'mail'],
        'mailjet_username' => ['type' => 'nullable_string', 'config' => 'mail.mailers.mailjet.username', 'secret' => false, 'section' => 'mail'],
        'mailjet_password' => ['type' => 'secret', 'config' => 'mail.mailers.mailjet.password', 'secret' => true, 'section' => 'mail'],
        'mail_failover_health_enabled' => ['type' => 'boolean', 'config' => 'mail.failover_monitoring.health_enabled', 'secret' => false, 'section' => 'mail'],
        'mail_failover_failure_threshold' => ['type' => 'integer', 'config' => 'mail.failover_monitoring.failure_threshold', 'secret' => false, 'section' => 'mail'],
        'mail_failover_cooldown_seconds' => ['type' => 'integer', 'config' => 'mail.failover_monitoring.cooldown_seconds', 'secret' => false, 'section' => 'mail'],

        // 6. Storage & Audit Retention
        'uploads_disk' => ['type' => 'string', 'config' => 'filesystems.upload_disk', 'secret' => false, 'section' => 'storage_audit'],
        'audit_log_prune_enabled' => ['type' => 'boolean', 'config' => 'audit.prune_enabled', 'secret' => false, 'section' => 'storage_audit'],
        'audit_log_retention_days' => ['type' => 'integer', 'config' => 'audit.retention_days', 'secret' => false, 'section' => 'storage_audit'],

        // 7. Offline-First PWA Sync & Functional Brackets
        'sync_enabled' => ['type' => 'boolean', 'config' => 'sync.enabled', 'secret' => false, 'section' => 'sync_brackets'],
        'sync_tracking_enabled' => ['type' => 'boolean', 'config' => 'sync.tracking_enabled', 'secret' => false, 'section' => 'sync_brackets'],
        'sync_min_client_version' => ['type' => 'string', 'config' => 'sync.min_client_version', 'secret' => false, 'section' => 'sync_brackets'],
        'sync_max_push_batch' => ['type' => 'integer', 'config' => 'sync.max_push_batch_size', 'secret' => false, 'section' => 'sync_brackets'],
        'sync_pull_limit' => ['type' => 'integer', 'config' => 'sync.default_pull_limit', 'secret' => false, 'section' => 'sync_brackets'],
        'sync_max_pull_limit' => ['type' => 'integer', 'config' => 'sync.max_pull_limit', 'secret' => false, 'section' => 'sync_brackets'],
        'brackets_enabled' => ['type' => 'boolean', 'config' => 'brackets.enabled', 'secret' => false, 'section' => 'sync_brackets'],
    ];

    /**
     * Hydrate Laravel runtime config from persisted sysadmin overrides in a single
     * cached query. Safe during migrations, fresh installs, and tests.
     */
    public function applyRuntimeOverrides(): void
    {
        try {
            if (! Schema::hasTable('platform_settings')) {
                return;
            }

            /** @var array<string, mixed> $rows */
            $rows = Cache::remember(self::CACHE_KEY, 300, static function (): array {
                return PlatformSetting::query()
                    ->where('key', 'like', self::KEY_PREFIX.'%')
                    ->pluck('value', 'key')
                    ->all();
            });

            foreach ($rows as $fullKey => $rawValue) {
                $key = substr((string) $fullKey, strlen(self::KEY_PREFIX));
                $meta = self::SCHEMA[$key] ?? null;

                if ($meta === null) {
                    continue;
                }

                $decoded = $this->decodeStoredValue($rawValue, $meta['type']);

                if ($meta['secret'] && ($decoded === null || $decoded === '')) {
                    continue;
                }

                config([$meta['config'] => $decoded]);
            }
        } catch (Throwable) {
            // Never block boot if database/cache is unavailable (e.g. during composer/artisan bootstrap).
        }
    }

    /**
     * Return full configuration snapshot: masked runtime values, editable values
     * grouped by section, secret configured flags, and production readiness checks.
     *
     * @return array<string, mixed>
     */
    public function inspect(): array
    {
        $editable = [];
        $secrets = [];

        foreach (self::SCHEMA as $key => $meta) {
            $current = config($meta['config']);

            if ($meta['secret']) {
                $secrets[$key.'_set'] = filled($current);

                continue;
            }

            $editable[$key] = match ($meta['type']) {
                'boolean' => (bool) $current,
                'integer' => (int) $current,
                'csv' => is_array($current) ? implode(',', $current) : (string) ($current ?? ''),
                'nullable_string' => $current !== null && $current !== '' ? (string) $current : '',
                default => (string) ($current ?? ''),
            };
        }

        $runtime = [
            'app' => [
                'name' => (string) config('app.name'),
                'env' => (string) config('app.env'),
                'debug' => (bool) config('app.debug'),
                'url' => (string) config('app.url'),
                'frontend_url' => (string) config('app.frontend_url'),
                'timezone' => (string) config('app.timezone'),
                'key_configured' => filled(config('app.key')),
                'trusted_proxies' => config('trustedproxy.proxies'),
            ],
            'database' => [
                'default' => (string) config('database.default'),
                'host' => (string) config('database.connections.'.config('database.default').'.host', 'local'),
                'database' => (string) config('database.connections.'.config('database.default').'.database', ''),
                'password_configured' => filled(config('database.connections.'.config('database.default').'.password')),
            ],
            'cache_session_queue' => [
                'cache_store' => (string) config('cache.default'),
                'session_driver' => (string) config('session.driver'),
                'session_store' => config('session.store'),
                'session_domain' => config('session.domain'),
                'session_secure_cookie' => (bool) config('session.secure'),
                'session_encrypt' => (bool) config('session.encrypt'),
                'session_same_site' => config('session.same_site'),
                'session_lifetime_minutes' => (int) config('session.lifetime'),
                'queue_connection' => (string) config('queue.default'),
                'redis_password_configured' => filled(config('database.redis.default.password')),
            ],
            'sanctum_cors' => [
                'stateful_domains' => config('sanctum.stateful', []),
                'allowed_origins' => config('cors.allowed_origins', []),
                'supports_credentials' => (bool) config('cors.supports_credentials'),
                'cors_max_age' => (int) config('cors.max_age'),
            ],
            'mail' => [
                'default_mailer' => (string) config('mail.default'),
                'from_address' => (string) config('mail.from.address'),
                'failover_order' => config('mail.mailers.failover.mailers', []),
                'mailtrap_configured' => filled(config('mail.mailers.mailtrap.username')) && filled(config('mail.mailers.mailtrap.password')),
                'mailjet_configured' => filled(config('mail.mailers.mailjet.username')) && filled(config('mail.mailers.mailjet.password')),
            ],
            'database_backup' => [
                'enabled' => (bool) config('database-backup.enabled'),
                'execute_synchronously' => (bool) config('database-backup.execute_synchronously', true),
                'disk' => (string) config('database-backup.disk'),
                'timezone' => (string) config('database-backup.timezone'),
                'notification_email' => config('database-backup.notifications.email'),
                'weekly_report_enabled' => (bool) config('database-backup.notifications.weekly_report_enabled', true),
                'weekly_report_day' => (int) config('database-backup.notifications.weekly_report_day', 1),
                'weekly_report_time' => (string) config('database-backup.notifications.weekly_report_time', '08:00'),
                'telegram_enabled' => (bool) config('database-backup.telegram.enabled', false),
                'telegram_bot_configured' => filled(config('database-backup.telegram.bot_token')),
            ],
            'audit' => [
                'prune_enabled' => (bool) config('audit.prune_enabled', true),
                'retention_days' => (int) config('audit.retention_days', 90),
            ],
            'docs_portals' => [
                'api_docs_enabled' => (bool) config('api-docs.enabled', false),
                'data_model_docs_enabled' => (bool) config('data-model-docs.enabled', false),
                'workflow_docs_enabled' => (bool) config('workflow-docs.enabled', false),
            ],
            'google_auth' => [
                'enabled' => (bool) config('services.google.enabled', false),
                'client_id_configured' => filled(config('services.google.client_id')),
                'client_secret_configured' => filled(config('services.google.client_secret')),
            ],
            'offline_sync' => [
                'enabled' => (bool) config('sync.enabled', false),
                'tracking_enabled' => (bool) config('sync.tracking_enabled', false),
                'min_client_version' => (string) config('sync.min_client_version', '1.0.0'),
                'max_push_batch_size' => (int) config('sync.max_push_batch_size', 50),
                'default_pull_limit' => (int) config('sync.default_pull_limit', 100),
                'max_pull_limit' => (int) config('sync.max_pull_limit', 250),
            ],
            'brackets' => [
                'enabled' => (bool) config('brackets.enabled', false),
            ],
        ];

        return [
            'env_filename' => $this->activeEnvFilename(),
            'runtime' => $runtime,
            'editable_overrides' => $editable,
            'secrets' => $secrets,
            'readiness_checks' => $this->readinessChecks($runtime),
        ];
    }

    /**
     * Persist validated operational settings (encrypting secrets) and apply them immediately.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public function updateOverrides(array $values): array
    {
        foreach ($values as $key => $value) {
            $meta = self::SCHEMA[$key] ?? null;

            if ($meta === null) {
                continue;
            }

            // Blank secret input means "keep existing stored secret".
            if ($meta['secret'] && ($value === null || trim((string) $value) === '')) {
                continue;
            }

            $storedValue = $this->encodeStoredValue($value, $meta['type']);
            $storageType = match ($meta['type']) {
                'boolean' => 'boolean',
                'integer' => 'integer',
                default => 'string',
            };

            PlatformSetting::query()->updateOrCreate(
                ['key' => self::KEY_PREFIX.$key],
                [
                    'value' => $storedValue,
                    'type' => $storageType,
                ]
            );
        }

        Cache::forget(self::CACHE_KEY);
        $this->applyRuntimeOverrides();

        return $this->inspect();
    }

    /**
     * Remove stored DB overrides (all or a specific section) to fall back to .env defaults.
     */
    public function resetOverrides(?string $section = null): int
    {
        $keysToDelete = [];

        foreach (self::SCHEMA as $key => $meta) {
            if ($section === null || $section === '' || $meta['section'] === $section) {
                $keysToDelete[] = self::KEY_PREFIX.$key;
            }
        }

        if ($keysToDelete === []) {
            return 0;
        }

        $deleted = PlatformSetting::query()->whereIn('key', $keysToDelete)->delete();
        Cache::forget(self::CACHE_KEY);

        return $deleted;
    }

    /**
     * Redact secret keys before writing to audit_logs.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public function redactForAudit(array $values): array
    {
        $sanitized = [];

        foreach ($values as $key => $value) {
            $meta = self::SCHEMA[$key] ?? null;
            if ($meta !== null && $meta['secret']) {
                $sanitized[$key] = filled($value) ? '[REDACTED]' : '(unchanged)';
            } else {
                $sanitized[$key] = $value;
            }
        }

        return $sanitized;
    }

    /**
     * Resolve the active environment filename (.env in local/testing, .env.docker in production).
     */
    public function activeEnvFilename(): string
    {
        return app()->isProduction() ? '.env.docker' : '.env';
    }

    /**
     * Generate a sanitized environment configuration snippet (.env for local,
     * .env.docker for production) with all secrets replaced by placeholders.
     */
    public function exportSanitizedEnvDocker(): string
    {
        $isProd = app()->isProduction();
        $filename = $this->activeEnvFilename();
        $origins = implode(',', (array) config('cors.allowed_origins', []));
        $stateful = implode(',', (array) config('sanctum.stateful', []));
        $failover = implode(',', (array) config('mail.mailers.failover.mailers', ['mailtrap', 'mailjet']));
        $backupEmail = (string) (config('database-backup.notifications.email') ?? '');

        $lines = [
            "# Sanitized {$filename} export (secrets replaced with placeholders)",
            'APP_NAME="'.(string) config('app.name', 'CourtFlex').'"',
            'APP_ENV='.(string) config('app.env', $isProd ? 'production' : 'local'),
            'APP_KEY=base64:REPLACE_WITH_APP_KEY',
            'APP_DEBUG='.((bool) config('app.debug') ? 'true' : 'false'),
            'APP_URL='.(string) config('app.url'),
            'APP_TIMEZONE='.(string) config('app.timezone', 'UTC'),
            'TRUSTED_PROXIES='.(string) (config('trustedproxy.proxies') ?: ($isProd ? '10.0.0.0/8,172.16.0.0/12,192.168.0.0/16,127.0.0.1' : '')),
            '',
            'DB_CONNECTION='.(string) config('database.default'),
            'DB_PASSWORD=REPLACE_WITH_DB_PASSWORD',
            'REDIS_PASSWORD=REPLACE_WITH_REDIS_PASSWORD',
            '',
            'CACHE_STORE='.(string) config('cache.default'),
            'SESSION_DRIVER='.(string) config('session.driver'),
            'SESSION_LIFETIME='.(int) config('session.lifetime', 120),
            'SESSION_DOMAIN='.(string) (config('session.domain') ?? 'null'),
            'SESSION_SECURE_COOKIE='.((bool) config('session.secure') ? 'true' : 'false'),
            'SESSION_ENCRYPT='.((bool) config('session.encrypt') ? 'true' : 'false'),
            'SESSION_SAME_SITE='.(string) config('session.same_site', 'lax'),
            '',
            'FRONTEND_URL='.(string) config('app.frontend_url'),
            'FRONTEND_ALLOWED_ORIGINS='.$origins,
            'SANCTUM_STATEFUL_DOMAINS='.$stateful,
            'SANCTUM_EXPIRATION='.(int) config('sanctum.expiration', 1440),
            'CORS_SUPPORTS_CREDENTIALS='.((bool) config('cors.supports_credentials', true) ? 'true' : 'false'),
            'CORS_MAX_AGE='.(int) config('cors.max_age', 86400),
            '',
            'MAIL_MAILER='.(string) config('mail.default', 'failover'),
            'MAIL_FAILOVER_ORDER='.$failover,
            'MAIL_FROM_ADDRESS='.(string) config('mail.from.address'),
            'MAIL_FROM_NAME="'.(string) config('mail.from.name').'"',
            'MAILTRAP_PASSWORD=REPLACE_WITH_MAILTRAP_PASSWORD',
            'MAILJET_PASSWORD=REPLACE_WITH_MAILJET_PASSWORD',
            '',
            'UPLOADS_DISK='.(string) config('filesystems.upload_disk', 'public'),
            'DB_BACKUP_ENABLED='.((bool) config('database-backup.enabled', true) ? 'true' : 'false'),
            'DB_BACKUP_SYNC='.((bool) config('database-backup.execute_synchronously', true) ? 'true' : 'false'),
            'DB_BACKUP_TIMEZONE='.(string) config('database-backup.timezone', 'Asia/Manila'),
            'DB_BACKUP_NOTIFICATION_EMAIL='.$backupEmail,
            'DB_BACKUP_WEEKLY_REPORT_ENABLED='.((bool) config('database-backup.notifications.weekly_report_enabled', true) ? 'true' : 'false'),
            'DB_BACKUP_WEEKLY_REPORT_DAY='.(int) config('database-backup.notifications.weekly_report_day', 1),
            'DB_BACKUP_WEEKLY_REPORT_TIME='.(string) config('database-backup.notifications.weekly_report_time', '08:00'),
            'TELEGRAM_BACKUP_ENABLED='.((bool) config('database-backup.telegram.enabled', false) ? 'true' : 'false'),
            'TELEGRAM_BACKUP_BOT_TOKEN=REPLACE_WITH_TELEGRAM_BOT_TOKEN',
            'TELEGRAM_BACKUP_WEBHOOK_SECRET=REPLACE_WITH_TELEGRAM_WEBHOOK_SECRET',
            '',
            'AUDIT_LOG_PRUNE_ENABLED='.((bool) config('audit.prune_enabled', true) ? 'true' : 'false'),
            'AUDIT_LOG_RETENTION_DAYS='.(int) config('audit.retention_days', 90),
            '',
            'API_DOCS_ENABLED='.((bool) config('api-docs.enabled', false) ? 'true' : 'false'),
            'DATA_MODEL_DOCS_ENABLED='.((bool) config('data-model-docs.enabled', false) ? 'true' : 'false'),
            'WORKFLOW_DOCS_ENABLED='.((bool) config('workflow-docs.enabled', false) ? 'true' : 'false'),
            'GOOGLE_AUTH='.((bool) config('services.google.enabled', false) ? 'true' : 'false'),
            '',
            'COURTFLEX_SYNC_ENABLED='.((bool) config('sync.enabled', false) ? 'true' : 'false'),
            'COURTFLEX_SYNC_TRACKING_ENABLED='.((bool) config('sync.tracking_enabled', false) ? 'true' : 'false'),
            'COURTFLEX_SYNC_MIN_CLIENT_VERSION='.(string) config('sync.min_client_version', '1.0.0'),
            'COURTFLEX_SYNC_MAX_PUSH_BATCH='.(int) config('sync.max_push_batch_size', 50),
            'COURTFLEX_SYNC_PULL_LIMIT='.(int) config('sync.default_pull_limit', 100),
            'COURTFLEX_SYNC_MAX_PULL_LIMIT='.(int) config('sync.max_pull_limit', 250),
            'COURTFLEX_BRACKETS_ENABLED='.((bool) config('brackets.enabled', false) ? 'true' : 'false'),
        ];

        return implode("\n", $lines)."\n";
    }

    private function encodeStoredValue(mixed $value, string $type): ?string
    {
        return match ($type) {
            'boolean' => filter_var($value, FILTER_VALIDATE_BOOLEAN) ? 'true' : 'false',
            'integer' => (string) (int) $value,
            'secret' => Crypt::encryptString(trim((string) $value)),
            'csv' => implode(',', array_values(array_filter(array_map('trim', explode(',', (string) $value))))),
            'nullable_string' => trim((string) ($value ?? '')) === '' ? null : trim((string) $value),
            default => trim((string) ($value ?? '')),
        };
    }

    private function decodeStoredValue(mixed $rawValue, string $type): mixed
    {
        if ($rawValue === null) {
            return match ($type) {
                'csv' => [],
                'boolean' => false,
                default => null,
            };
        }

        $str = (string) $rawValue;

        return match ($type) {
            'boolean' => filter_var($str, FILTER_VALIDATE_BOOLEAN),
            'integer' => (int) $str,
            'csv' => array_values(array_filter(array_map('trim', explode(',', $str)))),
            'secret' => $this->safeDecrypt($str),
            'nullable_string' => $str === '' ? null : $str,
            default => $str,
        };
    }

    private function safeDecrypt(string $encrypted): ?string
    {
        if ($encrypted === '') {
            return null;
        }

        try {
            return Crypt::decryptString($encrypted);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $runtime
     * @return list<array{key: string, passed: bool, severity: string, message: string}>
     */
    private function readinessChecks(array $runtime): array
    {
        $isProd = $runtime['app']['env'] === 'production';

        return [
            [
                'key' => 'app_debug_disabled',
                'passed' => ! $isProd || ! $runtime['app']['debug'],
                'severity' => 'high',
                'message' => 'APP_DEBUG must be false in production.',
            ],
            [
                'key' => 'https_app_url',
                'passed' => ! $isProd || str_starts_with((string) $runtime['app']['url'], 'https://'),
                'severity' => 'high',
                'message' => 'APP_URL should use https:// in production.',
            ],
            [
                'key' => 'trusted_proxies_configured',
                'passed' => ! $isProd || filled($runtime['app']['trusted_proxies']),
                'severity' => 'high',
                'message' => 'TRUSTED_PROXIES should list every proxy in front of the app. With * and two or more proxies, all visitors share one rate limit.',
            ],
            [
                'key' => 'session_encrypted',
                'passed' => ! $isProd || $runtime['cache_session_queue']['session_encrypt'],
                'severity' => 'medium',
                'message' => 'SESSION_ENCRYPT should be true in production.',
            ],
            [
                'key' => 'docs_disabled_in_prod',
                'passed' => ! $isProd || (
                    ! $runtime['docs_portals']['api_docs_enabled']
                    && ! $runtime['docs_portals']['data_model_docs_enabled']
                    && ! $runtime['docs_portals']['workflow_docs_enabled']
                ),
                'severity' => 'medium',
                'message' => 'Internal API/schema/workflow docs portals should be disabled in production.',
            ],
            [
                'key' => 'backup_notification_email_set',
                'passed' => filled($runtime['database_backup']['notification_email']),
                'severity' => 'low',
                'message' => 'DB_BACKUP_NOTIFICATION_EMAIL should be set to receive backup alerts and weekly reports.',
            ],
        ];
    }
}
