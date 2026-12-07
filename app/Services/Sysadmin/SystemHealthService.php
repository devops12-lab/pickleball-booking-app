<?php

namespace App\Services\Sysadmin;

use App\Enums\BackupStatus;
use App\Models\AuditLog;
use App\Models\DatabaseBackup;
use App\Models\EmailDeliveryLog;
use App\Services\Mail\MailProviderHealthMonitor;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;
use Throwable;

class SystemHealthService
{
    public const SCHEDULER_HEARTBEAT_KEY = 'sysadmin:scheduler_heartbeat';

    public function __construct(
        private readonly MailProviderHealthMonitor $mailHealth,
    ) {}

    /**
     * Collect full real-time infrastructure health checks and runtime metrics.
     *
     * @return array<string, mixed>
     */
    public function collect(): array
    {
        $database = $this->checkDatabase();
        $cache = $this->checkCacheAndRedis();
        $disk = $this->checkDisk();
        $queues = $this->checkQueues();
        $scheduler = $this->checkScheduler();
        $backups = $this->checkBackups();
        $mail = $this->checkMail();
        $runtime = $this->runtimeInfo();

        $statuses = [
            $database['status'],
            $cache['status'],
            $disk['status'],
            $queues['status'],
            $backups['status'],
            $mail['status'],
        ];

        $overall = in_array('down', $statuses, true)
            ? 'down'
            : (in_array('degraded', $statuses, true) ? 'degraded' : 'healthy');

        return [
            'overall_status' => $overall,
            'checked_at' => CarbonImmutable::now()->toIso8601String(),
            'checks' => [
                'database' => $database,
                'cache' => $cache,
                'disk' => $disk,
                'queues' => $queues,
                'scheduler' => $scheduler,
                'backups' => $backups,
                'mail' => $mail,
            ],
            'runtime' => $runtime,
        ];
    }

    /**
     * Condensed operations dashboard summary.
     *
     * @return array<string, mixed>
     */
    public function dashboard(): array
    {
        $health = $this->collect();

        return [
            'overall_status' => $health['overall_status'],
            'checked_at' => $health['checked_at'],
            'summary' => [
                'database_status' => $health['checks']['database']['status'],
                'database_latency_ms' => $health['checks']['database']['latency_ms'],
                'cache_status' => $health['checks']['cache']['status'],
                'disk_used_percent' => $health['checks']['disk']['used_percent'],
                'failed_jobs' => $health['checks']['queues']['failed_jobs'],
                'pending_jobs' => $health['checks']['queues']['pending_jobs'],
                'scheduler_alive' => $health['checks']['scheduler']['alive'],
                'last_backup_at' => $health['checks']['backups']['last_completed_at'],
                'backups_processing' => $health['checks']['backups']['processing_count'],
                'email_failures_24h' => $health['checks']['mail']['failed_24h'],
                'audit_logs_total' => Schema::hasTable('audit_logs') ? AuditLog::query()->count() : 0,
            ],
            'runtime' => $health['runtime'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function checkDatabase(): array
    {
        $start = microtime(true);
        $connection = (string) config('database.default');
        $driver = (string) config("database.connections.{$connection}.driver", $connection);
        $databaseName = (string) config("database.connections.{$connection}.database", '');

        try {
            DB::select('SELECT 1');
            $latencyMs = round((microtime(true) - $start) * 1000, 2);

            return [
                'status' => $latencyMs > 500 ? 'degraded' : 'healthy',
                'connection' => $connection,
                'driver' => $driver,
                'database' => $driver === 'sqlite' ? basename($databaseName) : $databaseName,
                'latency_ms' => $latencyMs,
            ];
        } catch (Throwable $exception) {
            return [
                'status' => 'down',
                'connection' => $connection,
                'driver' => $driver,
                'latency_ms' => null,
                'error' => 'Database connection failed.',
            ];
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function checkCacheAndRedis(): array
    {
        $store = (string) config('cache.default', 'database');
        $start = microtime(true);

        try {
            $probeKey = 'sysadmin:health_probe';
            Cache::put($probeKey, 'ok', 10);
            $ok = Cache::get($probeKey) === 'ok';
            $latencyMs = round((microtime(true) - $start) * 1000, 2);

            $redisInfo = null;
            if ($store === 'redis' || config('session.driver') === 'redis' || config('queue.default') === 'redis') {
                try {
                    $info = Redis::connection('default')->info();
                    $redisInfo = [
                        'used_memory_human' => $info['used_memory_human'] ?? ($info['Memory']['used_memory_human'] ?? null),
                        'connected_clients' => $info['connected_clients'] ?? ($info['Clients']['connected_clients'] ?? null),
                    ];
                } catch (Throwable) {
                    $redisInfo = ['error' => 'Unable to read Redis INFO'];
                }
            }

            return [
                'status' => $ok ? ($latencyMs > 300 ? 'degraded' : 'healthy') : 'degraded',
                'store' => $store,
                'session_driver' => (string) config('session.driver'),
                'queue_connection' => (string) config('queue.default'),
                'latency_ms' => $latencyMs,
                'redis' => $redisInfo,
            ];
        } catch (Throwable) {
            return [
                'status' => 'down',
                'store' => $store,
                'latency_ms' => null,
                'error' => 'Cache store probe failed.',
            ];
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function checkDisk(): array
    {
        $path = storage_path();
        $total = @disk_total_space($path);
        $free = @disk_free_space($path);

        if ($total === false || $free === false || $total <= 0) {
            return [
                'status' => 'degraded',
                'used_percent' => null,
                'free_bytes' => null,
                'total_bytes' => null,
            ];
        }

        $used = $total - $free;
        $usedPercent = round(($used / $total) * 100, 1);

        $status = $usedPercent >= 90 ? 'down' : ($usedPercent >= 80 ? 'degraded' : 'healthy');

        return [
            'status' => $status,
            'used_percent' => $usedPercent,
            'free_bytes' => (int) $free,
            'total_bytes' => (int) $total,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function checkQueues(): array
    {
        $failedJobs = Schema::hasTable('failed_jobs')
            ? DB::table('failed_jobs')->count()
            : 0;

        $pendingJobs = Schema::hasTable('jobs')
            ? DB::table('jobs')->count()
            : 0;

        return [
            'status' => $failedJobs > 0 ? 'degraded' : 'healthy',
            'connection' => (string) config('queue.default'),
            'pending_jobs' => $pendingJobs,
            'failed_jobs' => $failedJobs,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function checkScheduler(): array
    {
        $lastBeat = Cache::get(self::SCHEDULER_HEARTBEAT_KEY);
        $alive = false;

        if (is_string($lastBeat) && $lastBeat !== '') {
            try {
                $alive = CarbonImmutable::parse($lastBeat)->greaterThan(CarbonImmutable::now()->subMinutes(5));
            } catch (Throwable) {
                $alive = false;
            }
        }

        return [
            'status' => $alive ? 'healthy' : 'degraded',
            'alive' => $alive,
            'last_heartbeat_at' => is_string($lastBeat) ? $lastBeat : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function checkBackups(): array
    {
        if (! Schema::hasTable('database_backups')) {
            return [
                'status' => 'degraded',
                'total_snapshots' => 0,
                'processing_count' => 0,
                'failed_24h' => 0,
                'last_completed_at' => null,
            ];
        }

        $total = DatabaseBackup::query()->count();
        $processing = DatabaseBackup::query()->where('status', BackupStatus::Processing->value)->count();
        $failed24h = DatabaseBackup::query()
            ->where('status', BackupStatus::Failed->value)
            ->where('created_at', '>=', now()->subDay())
            ->count();
        $lastCompleted = DatabaseBackup::query()
            ->where('status', BackupStatus::Completed->value)
            ->latest('completed_at')
            ->value('completed_at');

        return [
            'status' => $failed24h > 0 ? 'degraded' : 'healthy',
            'total_snapshots' => $total,
            'processing_count' => $processing,
            'failed_24h' => $failed24h,
            'last_completed_at' => $lastCompleted ? CarbonImmutable::parse((string) $lastCompleted)->toIso8601String() : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function checkMail(): array
    {
        $providers = [];
        foreach ((array) config('mail.mailers.failover.mailers', ['mailtrap', 'mailjet']) as $provider) {
            if (! is_string($provider) || trim($provider) === '') {
                continue;
            }
            $providers[$provider] = [
                'healthy' => $this->mailHealth->isHealthy($provider),
                'in_cooldown' => ! $this->mailHealth->isHealthy($provider),
            ];
        }

        $sent24h = 0;
        $failed24h = 0;

        if (Schema::hasTable('email_delivery_logs')) {
            $since = now()->subDay();
            $sent24h = EmailDeliveryLog::query()->where('status', 'sent')->where('attempted_at', '>=', $since)->count();
            $failed24h = EmailDeliveryLog::query()->where('status', '!=', 'sent')->where('attempted_at', '>=', $since)->count();
        }

        $allInCooldown = $providers !== [] && collect($providers)->every(fn (array $p): bool => $p['in_cooldown']);

        return [
            'status' => $allInCooldown ? 'down' : ($failed24h > 0 ? 'degraded' : 'healthy'),
            'mailer' => (string) config('mail.default'),
            'providers' => $providers,
            'sent_24h' => $sent24h,
            'failed_24h' => $failed24h,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function runtimeInfo(): array
    {
        $opcacheEnabled = function_exists('opcache_get_status') && is_array(@opcache_get_status(false));

        return [
            'php_version' => PHP_VERSION,
            'laravel_version' => app()->version(),
            'app_env' => (string) config('app.env'),
            'app_debug' => (bool) config('app.debug'),
            'timezone' => (string) config('app.timezone'),
            'memory_limit' => (string) ini_get('memory_limit'),
            'opcache_enabled' => $opcacheEnabled,
            'maintenance_mode' => app()->isDownForMaintenance(),
        ];
    }
}
