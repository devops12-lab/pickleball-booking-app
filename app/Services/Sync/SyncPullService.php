<?php

namespace App\Services\Sync;

use App\Models\SyncChangeLog;
use App\Models\SyncCheckpoint;
use App\Models\SyncDevice;
use App\Models\TenantUser;
use App\Models\User;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

class SyncPullService
{
    public function __construct(
        private readonly SyncChangeTracker $tracker,
    ) {}

    /**
     * Pull incremental changes since $cursor using monotonic server sequences.
     * Strictly filters by the authenticated user's accessible tenants and ownership
     * so cross-club data leakage is impossible.
     *
     * @return array<string, mixed>
     */
    public function pull(
        User $user,
        string $deviceId,
        int $cursor,
        int $limit = 100,
        ?int $ackCursor = null,
    ): array {
        $maxLimit = (int) config('sync.max_pull_limit', 250);
        $effectiveLimit = max(1, min($limit, $maxLimit));

        $device = SyncDevice::query()->updateOrCreate(
            ['user_id' => $user->id, 'device_id' => $deviceId],
            ['last_seen_at' => now()],
        );

        if ($device->isRevoked()) {
            throw new AccessDeniedHttpException('This device has been revoked from offline synchronization.');
        }

        // If change logs were pruned past this device's cursor, force a clean re-bootstrap
        // so deleted records (tombstones) are never missed.
        $earliestSequence = $this->tracker->earliestRetainedSequence();
        if ($cursor > 0 && $earliestSequence > 1 && $cursor < ($earliestSequence - 1)) {
            return [
                'changes' => [],
                'tombstones' => [],
                'next_cursor' => $this->tracker->latestSequence(),
                'has_more' => false,
                'requires_rebootstrap' => true,
                'server_time' => now()->toIso8601String(),
                'permission_version' => (int) ($user->getAttributes()['version'] ?? 1),
            ];
        }

        // Advance checkpoint only when the client explicitly acknowledges
        // previously persisted server changes.
        if ($ackCursor !== null && $ackCursor >= 0) {
            SyncCheckpoint::query()->updateOrCreate(
                ['user_id' => $user->id, 'device_id' => $deviceId],
                [
                    'last_sequence' => $ackCursor,
                    'permission_version' => (int) ($user->getAttributes()['version'] ?? 1),
                    'last_synced_at' => now(),
                ],
            );
        }

        $tenantIds = TenantUser::query()
            ->where('user_id', $user->id)
            ->where('status', 'active')
            ->pluck('tenant_id')
            ->unique()
            ->values();

        $isAdmin = $user->hasRole('admin') || $user->hasRole('sysadmin');

        $query = SyncChangeLog::query()
            ->where('sequence', '>', $cursor)
            ->orderBy('sequence');

        if (! $isAdmin) {
            $query->where(function ($scope) use ($user, $tenantIds): void {
                $scope->where('user_id', $user->id)
                    ->orWhere(function ($public): void {
                        $public->whereNull('tenant_id')->whereNull('user_id');
                    });

                if ($tenantIds->isNotEmpty()) {
                    $scope->orWhereIn('tenant_id', $tenantIds);
                }
            });
        }

        $rows = $query->limit($effectiveLimit + 1)->get();
        $hasMore = $rows->count() > $effectiveLimit;
        $page = $hasMore ? $rows->slice(0, $effectiveLimit)->values() : $rows->values();

        $changes = [];
        $tombstones = [];
        $nextCursor = $cursor;

        foreach ($page as $row) {
            $nextCursor = max($nextCursor, (int) $row->sequence);

            if ($row->action === SyncChangeLog::ACTION_DELETE) {
                $tombstones[] = [
                    'sequence' => (int) $row->sequence,
                    'entity_type' => $row->entity_type,
                    'entity_id' => $row->entity_id,
                    'version' => (int) $row->version,
                    'deleted_at' => $row->created_at?->toIso8601String(),
                ];
            } else {
                $changes[] = [
                    'sequence' => (int) $row->sequence,
                    'entity_type' => $row->entity_type,
                    'entity_id' => $row->entity_id,
                    'tenant_id' => $row->tenant_id !== null ? (string) $row->tenant_id : null,
                    'version' => (int) $row->version,
                    'origin_device_id' => $row->origin_device_id,
                    'payload' => $row->payload_snapshot ?? [],
                    'updated_at' => $row->created_at?->toIso8601String(),
                ];
            }
        }

        return [
            'changes' => $changes,
            'tombstones' => $tombstones,
            'next_cursor' => $nextCursor,
            'has_more' => $hasMore,
            'requires_rebootstrap' => false,
            'server_time' => now()->toIso8601String(),
            'permission_version' => (int) ($user->getAttributes()['version'] ?? 1),
        ];
    }
}
