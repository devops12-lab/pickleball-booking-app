<?php

namespace App\Services\Sync;

use App\Models\AuditLog;
use App\Models\Booking;
use App\Models\GameMatch;
use App\Models\SyncConflict;
use App\Models\TenantUser;
use App\Models\User;
use App\Support\Compat\MatchEngine;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

class SyncConflictService
{
    public function __construct(
        private readonly SyncChangeTracker $tracker,
    ) {}

    /**
     * List conflicts accessible to the authenticated user (own or managed venues).
     *
     * @return Collection<int, SyncConflict>
     */
    public function listForUser(User $user, ?string $status = SyncConflict::STATUS_OPEN): Collection
    {
        $tenantIds = TenantUser::query()
            ->where('user_id', $user->id)
            ->where('status', 'active')
            ->pluck('tenant_id')
            ->unique()
            ->values();

        return SyncConflict::query()
            ->when($status !== null && $status !== 'all', fn ($q) => $q->where('status', $status))
            ->when(! ($user->hasRole('admin') || $user->hasRole('sysadmin')), function ($query) use ($user, $tenantIds): void {
                $query->where(function ($scope) use ($user, $tenantIds): void {
                    $scope->where('user_id', $user->id);
                    if ($tenantIds->isNotEmpty()) {
                        $scope->orWhereIn('tenant_id', $tenantIds);
                    }
                });
            })
            ->orderByDesc('created_at')
            ->limit(100)
            ->get();
    }

    /**
     * Resolve an open conflict using an authorized strategy.
     *
     * @param  array<string, mixed>|null  $mergedPayload
     */
    public function resolve(
        User $user,
        SyncConflict $conflict,
        string $resolution,
        ?string $notes = null,
        ?array $mergedPayload = null,
    ): SyncConflict {
        if (! $this->canResolve($user, $conflict)) {
            throw new AccessDeniedHttpException('You do not have permission to resolve this conflict.');
        }

        return DB::transaction(function () use ($user, $conflict, $resolution, $notes, $mergedPayload): SyncConflict {
            $statusMap = [
                'keep_server' => SyncConflict::STATUS_KEEP_SERVER,
                'apply_local' => SyncConflict::STATUS_APPLY_LOCAL,
                'merge' => SyncConflict::STATUS_MERGED,
                'dismiss' => SyncConflict::STATUS_DISMISSED,
            ];

            $newStatus = $statusMap[$resolution] ?? SyncConflict::STATUS_KEEP_SERVER;

            // Bookings with slot_taken can NEVER overwrite a confirmed reservation via apply_local
            if ($conflict->entity_type === 'booking' && $conflict->reason === 'slot_taken' && $resolution === 'apply_local') {
                throw new AccessDeniedHttpException('Conflicting booking slots cannot overwrite an existing reservation.');
            }

            if (in_array($resolution, ['apply_local', 'merge'], true)) {
                $payload = $resolution === 'merge' && $mergedPayload !== null
                    ? $mergedPayload
                    : $conflict->local_payload;

                $this->applyResolvedPayload($user, $conflict, $payload);
            }

            $conflict->status = $newStatus;
            $conflict->resolved_by = $user->id;
            $conflict->resolved_at = now();
            $conflict->resolution_notes = $notes;
            $conflict->save();

            AuditLog::query()->create([
                'tenant_id' => $conflict->tenant_id,
                'user_id' => $user->id,
                'action' => 'sync.conflict.resolved',
                'entity_type' => $conflict->entity_type,
                'entity_id' => is_numeric($conflict->entity_id) ? (int) $conflict->entity_id : null,
                'old_values' => ['status' => SyncConflict::STATUS_OPEN],
                'new_values' => ['status' => $newStatus, 'resolution' => $resolution],
            ]);

            return $conflict->fresh();
        });
    }

    private function canResolve(User $user, SyncConflict $conflict): bool
    {
        if ($user->hasRole('admin') || $user->hasRole('sysadmin')) {
            return true;
        }

        if ((int) $conflict->user_id === (int) $user->id) {
            return true;
        }

        if ($conflict->tenant_id === null) {
            return false;
        }

        return TenantUser::query()
            ->where('user_id', $user->id)
            ->where('tenant_id', $conflict->tenant_id)
            ->where('status', 'active')
            ->exists();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function applyResolvedPayload(User $user, SyncConflict $conflict, array $payload): void
    {
        if ($conflict->entity_type === 'booking' && is_numeric($conflict->entity_id)) {
            $booking = Booking::query()->lockForUpdate()->find((int) $conflict->entity_id);
            if ($booking !== null && array_key_exists('notes', $payload)) {
                $newVersion = ((int) ($booking->getAttributes()['version'] ?? 1)) + 1;
                $booking->notes = $payload['notes'] !== null ? mb_substr(trim((string) $payload['notes']), 0, 300) : null;
                $booking->setAttribute('version', $newVersion);
                $booking->save();

                $this->tracker->recordUpsert('booking', $booking->id, (int) $booking->tenant_id, (int) $booking->user_id, $newVersion, [
                    'id' => (string) $booking->id,
                    'status' => $booking->status,
                    'notes' => $booking->notes,
                    'version' => $newVersion,
                ]);
            }

            return;
        }

        if ($conflict->entity_type === 'match_score_event' && is_numeric($conflict->entity_id)) {
            $match = GameMatch::query()->lockForUpdate()->find((int) $conflict->entity_id);
            if ($match !== null) {
                $eventUuid = (string) ($payload['event_uuid'] ?? "resolved-{$conflict->id}");
                $type = (string) ($payload['type'] ?? 'rally');
                $winner = isset($payload['winner']) ? (int) $payload['winner'] : null;

                MatchEngine::recordEvent($match, $eventUuid, $type, $winner, (int) $user->id);
                $match->refresh();
                $newVersion = ((int) ($match->getAttributes()['version'] ?? 1)) + 1;
                $match->setAttribute('version', $newVersion);
                $match->save();

                $this->tracker->recordUpsert('match', $match->id, $match->venue_id ? (int) $match->venue_id : null, (int) $user->id, $newVersion, [
                    'id' => (string) $match->id,
                    'status' => $match->status,
                    'score' => $match->score,
                    'version' => $newVersion,
                ]);
            }
        }
    }
}
