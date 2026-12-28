<?php

namespace App\Services\Sync;

use App\Models\SyncChangeLog;

class SyncChangeTracker
{
    private static bool $autoTrackingSuppressed = false;

    /**
     * Run a callback while suppressing automatic Eloquent observer tracking
     * (used by SyncPushService / SyncConflictService which record explicit
     * device-attributed change log entries).
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public static function withoutAutoTracking(callable $callback): mixed
    {
        $previous = self::$autoTrackingSuppressed;
        self::$autoTrackingSuppressed = true;

        try {
            return $callback();
        } finally {
            self::$autoTrackingSuppressed = $previous;
        }
    }

    /**
     * Turn the observer back on inside a suppressed callback.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public static function withAutoTracking(callable $callback): mixed
    {
        $previous = self::$autoTrackingSuppressed;
        self::$autoTrackingSuppressed = false;

        try {
            return $callback();
        } finally {
            self::$autoTrackingSuppressed = $previous;
        }
    }

    public static function isAutoTrackingSuppressed(): bool
    {
        return self::$autoTrackingSuppressed;
    }

    /**
     * Record an upsert event into the monotonic change log when tracking is enabled.
     *
     * @param  array<string, mixed>|null  $snapshot
     */
    public function recordUpsert(
        string $entityType,
        string|int $entityId,
        ?int $tenantId = null,
        ?int $userId = null,
        int $version = 1,
        ?array $snapshot = null,
        ?string $originDeviceId = null,
    ): ?SyncChangeLog {
        if (! config('sync.tracking_enabled', false)) {
            return null;
        }

        return SyncChangeLog::query()->create([
            'entity_type' => $entityType,
            'entity_id' => (string) $entityId,
            'tenant_id' => $tenantId,
            'user_id' => $userId,
            'action' => SyncChangeLog::ACTION_UPSERT,
            'version' => max(1, $version),
            'payload_snapshot' => $snapshot,
            'origin_device_id' => $originDeviceId,
            'created_at' => now(),
        ]);
    }

    /**
     * Record a tombstone delete event into the monotonic change log.
     */
    public function recordDelete(
        string $entityType,
        string|int $entityId,
        ?int $tenantId = null,
        ?int $userId = null,
        int $version = 1,
        ?string $originDeviceId = null,
    ): ?SyncChangeLog {
        if (! config('sync.tracking_enabled', false)) {
            return null;
        }

        return SyncChangeLog::query()->create([
            'entity_type' => $entityType,
            'entity_id' => (string) $entityId,
            'tenant_id' => $tenantId,
            'user_id' => $userId,
            'action' => SyncChangeLog::ACTION_DELETE,
            'version' => max(1, $version),
            'payload_snapshot' => null,
            'origin_device_id' => $originDeviceId,
            'created_at' => now(),
        ]);
    }

    /**
     * Return the current highest monotonic sequence cursor.
     */
    public function latestSequence(): int
    {
        return (int) (SyncChangeLog::query()->max('sequence') ?? 0);
    }

    /**
     * Return the earliest retained sequence cursor (0 when log is empty).
     */
    public function earliestRetainedSequence(): int
    {
        return (int) (SyncChangeLog::query()->min('sequence') ?? 0);
    }
}
