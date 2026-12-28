<?php

namespace App\Services\Sync;

use App\Models\OfflineEventHold;
use App\Models\OpenPlaySession;
use App\Models\Tournament;
use App\Models\User;
use App\Services\AuditLogService;
use App\Support\Compat\CompetitionView;
use App\Support\Compat\Contract;
use Illuminate\Support\Facades\DB;

/**
 * One device runs an open play session or tournament while it may be offline.
 * Disconnected devices can't see each other, so two running the same queue
 * would produce two different sets of matches. Only the holder's changes to
 * the event's structure are applied; others become conflicts for review.
 */
class OfflineHoldService
{
    public function __construct(private readonly AuditLogService $auditLogs) {}

    /** How long a hold lasts without being renewed (renewed each time the event is prepared). */
    public static function hours(): int
    {
        return max(1, (int) config('sync.event_hold_hours', 24));
    }

    /** Who may run an event offline: the people who may run it online. */
    public function canHold(User $user, OpenPlaySession|Tournament $event): bool
    {
        $userId = (int) $user->id;

        if ($event instanceof OpenPlaySession) {
            return Contract::canManageOpenPlay($event, $userId);
        }

        return (int) $event->organizer_id === $userId
            || ($event->tenant_id !== null && CompetitionView::canManageVenue((int) $event->tenant_id, $userId))
            || $user->isAdmin();
    }

    public static function typeOf(OpenPlaySession|Tournament $event): string
    {
        return $event instanceof OpenPlaySession ? OfflineEventHold::EVENT_OPEN_PLAY : OfflineEventHold::EVENT_TOURNAMENT;
    }

    /** The live hold on an event, if any. */
    public function current(string $eventType, int $eventId): ?OfflineEventHold
    {
        return OfflineEventHold::query()
            ->with('user:id,name')
            ->where('event_type', $eventType)
            ->where('event_id', $eventId)
            ->live()
            ->first();
    }

    /**
     * Takes the hold for this device, renews it, or reports who has it.
     *
     * @return array{status: 'taken'|'renewed'|'held_elsewhere', hold: OfflineEventHold}
     */
    public function acquire(User $user, string $deviceId, ?string $deviceLabel, OpenPlaySession|Tournament $event, bool $takeOver = false): array
    {
        $type = self::typeOf($event);
        $key = OfflineEventHold::activeKey($type, (int) $event->id);

        return DB::transaction(function () use ($user, $deviceId, $deviceLabel, $event, $takeOver, $type, $key): array {
            $existing = OfflineEventHold::query()->where('active_key', $key)->lockForUpdate()->first();

            if ($existing !== null && $existing->expires_at->isPast()) {
                $existing->forceFill(['released_at' => now(), 'end_reason' => 'expired', 'active_key' => null])->save();
                $existing = null;
            }

            if ($existing !== null && $existing->device_id === $deviceId && (int) $existing->user_id === (int) $user->id) {
                $existing->forceFill(['expires_at' => now()->addHours(self::hours()), 'device_label' => $deviceLabel ?? $existing->device_label])->save();

                return ['status' => 'renewed', 'hold' => $existing->load('user:id,name')];
            }

            if ($existing !== null && ! $takeOver) {
                return ['status' => 'held_elsewhere', 'hold' => $existing->load('user:id,name')];
            }

            if ($existing !== null) {
                $existing->forceFill([
                    'released_at' => now(),
                    'end_reason' => OfflineEventHold::ENDED_TAKEN_OVER,
                    'ended_by' => $user->id,
                    'active_key' => null,
                ])->save();

                $this->auditLogs->log(
                    action: 'offline_hold.taken_over',
                    entity: $event,
                    tenantId: $event->tenant_id !== null ? (int) $event->tenant_id : null,
                    user: $user,
                    oldValues: ['user_id' => $existing->user_id, 'device_id' => $existing->device_id, 'device_label' => $existing->device_label],
                    newValues: ['user_id' => $user->id, 'device_id' => $deviceId, 'device_label' => $deviceLabel],
                );
            }

            $hold = OfflineEventHold::query()->create([
                'event_type' => $type,
                'event_id' => $event->id,
                'user_id' => $user->id,
                'device_id' => $deviceId,
                'device_label' => $deviceLabel,
                'expires_at' => now()->addHours(self::hours()),
                'active_key' => $key,
            ]);

            return ['status' => 'taken', 'hold' => $hold->load('user:id,name')];
        });
    }

    /** This device stops running the event offline. */
    public function release(User $user, string $deviceId, OpenPlaySession|Tournament $event): bool
    {
        return OfflineEventHold::query()
            ->where('active_key', OfflineEventHold::activeKey(self::typeOf($event), (int) $event->id))
            ->where('device_id', $deviceId)
            ->where('user_id', $user->id)
            ->update(['released_at' => now(), 'end_reason' => OfflineEventHold::ENDED_RELEASED, 'ended_by' => $user->id, 'active_key' => null]) > 0;
    }

    /**
     * The live hold of another device on this event, when that should stop this device's change.
     */
    public function heldElsewhere(string $eventType, int $eventId, string $deviceId): ?OfflineEventHold
    {
        $hold = $this->current($eventType, $eventId);

        return $hold !== null && $hold->device_id !== $deviceId ? $hold : null;
    }

    /**
     * @return array{device_id: string, device_label: string|null, user_id: string, user_name: string, since: string|null, expires_at: string|null}
     */
    public static function view(OfflineEventHold $hold): array
    {
        return [
            'device_id' => $hold->device_id,
            'device_label' => $hold->device_label,
            'user_id' => (string) $hold->user_id,
            'user_name' => (string) ($hold->user?->name ?? 'Someone'),
            'since' => $hold->created_at?->toIso8601String(),
            'expires_at' => $hold->expires_at?->toIso8601String(),
        ];
    }
}
