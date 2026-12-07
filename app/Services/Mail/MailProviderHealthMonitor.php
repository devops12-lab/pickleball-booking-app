<?php

namespace App\Services\Mail;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Cache-backed circuit breaker and health monitor for SMTP providers.
 *
 * Prevents hammering a provider whose quota is exhausted or whose endpoint is
 * repeatedly rejecting connections/credentials, while automatically recovering
 * once the cooldown expires.
 */
class MailProviderHealthMonitor
{
    private const CACHE_PREFIX = 'mail:failover:health:';

    /**
     * Return true when the provider is healthy (not currently in cooldown).
     */
    public function isHealthy(string $provider): bool
    {
        if (! $this->isEnabled()) {
            return true;
        }

        $state = $this->readState($provider);

        if ($state === null || empty($state['degraded_until'])) {
            return true;
        }

        return Carbon::parse($state['degraded_until'])->isPast();
    }

    /**
     * Order providers with healthy ones first, preserving configured priority
     * order. If all providers are in cooldown, all are still returned in
     * configured order as a last-resort fallback.
     *
     * @param  list<string>  $providers
     * @return list<string>
     */
    public function prioritize(array $providers): array
    {
        if (! $this->isEnabled() || count($providers) <= 1) {
            return array_values($providers);
        }

        $healthy = [];
        $degraded = [];

        foreach ($providers as $provider) {
            if ($this->isHealthy($provider)) {
                $healthy[] = $provider;
            } else {
                $degraded[] = $provider;
            }
        }

        return array_values([...$healthy, ...$degraded]);
    }

    /**
     * Record a successful delivery and reset consecutive failures.
     */
    public function recordSuccess(string $provider): void
    {
        if (! $this->isEnabled()) {
            return;
        }

        $this->writeState($provider, [
            'status' => 'healthy',
            'consecutive_failures' => 0,
            'last_failure_category' => null,
            'last_failure_at' => null,
            'last_success_at' => now()->toIso8601String(),
            'degraded_until' => null,
        ]);
    }

    /**
     * Record a provider failure. Quota rejections enter cooldown immediately;
     * connection/authentication failures enter cooldown after reaching the
     * configured consecutive failure threshold.
     */
    public function recordFailure(string $provider, string $category, bool $penalizeHealth): void
    {
        if (! $this->isEnabled() || ! $penalizeHealth) {
            return;
        }

        $state = $this->readState($provider) ?? [
            'status' => 'healthy',
            'consecutive_failures' => 0,
            'last_failure_category' => null,
            'last_failure_at' => null,
            'last_success_at' => null,
            'degraded_until' => null,
        ];

        $consecutive = ((int) ($state['consecutive_failures'] ?? 0)) + 1;
        $threshold = max(1, (int) config('mail.failover_monitoring.failure_threshold', 3));
        $cooldownSeconds = $category === SmtpErrorClassifier::CATEGORY_QUOTA
            ? max(30, (int) config('mail.failover_monitoring.quota_cooldown_seconds', 900))
            : max(10, (int) config('mail.failover_monitoring.cooldown_seconds', 180));

        $shouldDegrade = $category === SmtpErrorClassifier::CATEGORY_QUOTA || $consecutive >= $threshold;

        $this->writeState($provider, [
            'status' => $shouldDegrade ? 'degraded' : 'healthy',
            'consecutive_failures' => $consecutive,
            'last_failure_category' => $category,
            'last_failure_at' => now()->toIso8601String(),
            'last_success_at' => $state['last_success_at'] ?? null,
            'degraded_until' => $shouldDegrade ? now()->addSeconds($cooldownSeconds)->toIso8601String() : null,
        ]);
    }

    /**
     * Reset a provider's cached health state.
     */
    public function reset(string $provider): void
    {
        try {
            Cache::forget(self::CACHE_PREFIX.$provider);
        } catch (Throwable) {
            // Cache outages must never block email delivery.
        }
    }

    /**
     * Inspect current health state for operational visibility.
     *
     * @return array{
     *     provider: string,
     *     healthy: bool,
     *     consecutive_failures: int,
     *     last_failure_category: ?string,
     *     last_failure_at: ?string,
     *     last_success_at: ?string,
     *     degraded_until: ?string
     * }
     */
    public function getStatus(string $provider): array
    {
        $state = $this->readState($provider);

        return [
            'provider' => $provider,
            'healthy' => $this->isHealthy($provider),
            'consecutive_failures' => (int) ($state['consecutive_failures'] ?? 0),
            'last_failure_category' => $state['last_failure_category'] ?? null,
            'last_failure_at' => $state['last_failure_at'] ?? null,
            'last_success_at' => $state['last_success_at'] ?? null,
            'degraded_until' => $state['degraded_until'] ?? null,
        ];
    }

    private function isEnabled(): bool
    {
        return (bool) config('mail.failover_monitoring.health_enabled', true);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readState(string $provider): ?array
    {
        try {
            $value = Cache::get(self::CACHE_PREFIX.$provider);

            return is_array($value) ? $value : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function writeState(string $provider, array $state): void
    {
        try {
            $ttl = max(
                (int) config('mail.failover_monitoring.quota_cooldown_seconds', 900),
                (int) config('mail.failover_monitoring.cooldown_seconds', 180),
            ) + 300;

            Cache::put(self::CACHE_PREFIX.$provider, $state, $ttl);
        } catch (Throwable) {
            // Cache outages must never block email delivery.
        }
    }
}
