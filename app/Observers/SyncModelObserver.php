<?php

namespace App\Observers;

use App\Models\Booking;
use App\Models\Club;
use App\Models\Court;
use App\Models\GameMatch;
use App\Models\NotificationPreference;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Models\OpenPlayTeam;
use App\Models\PlayerProfile;
use App\Models\Tournament;
use App\Models\TournamentMatch;
use App\Services\Sync\SyncChangeTracker;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;

/**
 * Instruments standard online Eloquent write paths (controllers, services, jobs,
 * scheduled commands) so every domain change is reflected in `sync_change_logs`
 * for incremental `/api/v1/sync/pull` delivery.
 *
 * Completely dormant (zero DB writes) when `config('sync.tracking_enabled')` is false
 * or while `SyncChangeTracker::withoutAutoTracking()` is active.
 */
class SyncModelObserver
{
    /**
     * @var array<class-string<Model>, string>
     */
    private const array ENTITY_MAP = [
        Booking::class => 'booking',
        GameMatch::class => 'match',
        OpenPlaySession::class => 'open_play_session',
        OpenPlayParticipant::class => 'open_play_participant',
        OpenPlayMatch::class => 'open_play_match',
        OpenPlayTeam::class => 'open_play_team',
        Tournament::class => 'tournament',
        TournamentMatch::class => 'tournament_match',
        Court::class => 'court',
        Club::class => 'club',
        PlayerProfile::class => 'player_profile',
        NotificationPreference::class => 'notification_preference',
    ];

    /**
     * Sensitive attributes that must never be copied into change-log snapshots.
     *
     * @var list<string>
     */
    private const array REDACTED_KEYS = [
        'password',
        'remember_token',
        'two_factor_secret',
        'two_factor_recovery_codes',
        'mfa_secret',
    ];

    public function __construct(
        private readonly SyncChangeTracker $tracker,
    ) {}

    public function created(Model $model): void
    {
        $this->trackUpsert($model);
    }

    public function updated(Model $model): void
    {
        $this->trackUpsert($model);
    }

    public function deleted(Model $model): void
    {
        if (! $this->shouldTrack()) {
            return;
        }

        $entityType = self::ENTITY_MAP[$model::class] ?? null;
        if ($entityType === null) {
            return;
        }

        $this->tracker->recordDelete(
            entityType: $entityType,
            entityId: (string) $model->getKey(),
            tenantId: $this->extractTenantId($model),
            userId: $this->extractUserId($model),
            version: $this->extractVersion($model),
        );
    }

    private function trackUpsert(Model $model): void
    {
        if (! $this->shouldTrack()) {
            return;
        }

        $entityType = self::ENTITY_MAP[$model::class] ?? null;
        if ($entityType === null) {
            return;
        }

        $snapshot = $this->buildSnapshot($model);

        try {
            $this->tracker->recordUpsert(
                entityType: $entityType,
                entityId: (string) $model->getKey(),
                tenantId: $this->extractTenantId($model),
                userId: $this->extractUserId($model),
                version: $this->extractVersion($model),
                snapshot: $snapshot,
            );
        } catch (\Throwable $e) {
            Log::warning('sync.observer.upsert_failed', [
                'entity_type' => $entityType,
                'entity_id' => (string) $model->getKey(),
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function shouldTrack(): bool
    {
        return (bool) config('sync.tracking_enabled', false)
            && ! SyncChangeTracker::isAutoTrackingSuppressed();
    }

    private function extractTenantId(Model $model): ?int
    {
        $attrs = $model->getAttributes();
        foreach (['tenant_id', 'venue_id'] as $col) {
            if (isset($attrs[$col]) && is_numeric($attrs[$col])) {
                return (int) $attrs[$col];
            }
        }

        return null;
    }

    private function extractUserId(Model $model): ?int
    {
        $attrs = $model->getAttributes();
        foreach (['user_id', 'host_id', 'scorer_id', 'created_by'] as $col) {
            if (isset($attrs[$col]) && is_numeric($attrs[$col])) {
                return (int) $attrs[$col];
            }
        }

        return null;
    }

    private function extractVersion(Model $model): int
    {
        $attrs = $model->getAttributes();

        return isset($attrs['version']) && is_numeric($attrs['version'])
            ? max(1, (int) $attrs['version'])
            : 1;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildSnapshot(Model $model): array
    {
        $data = $model->getAttributes();
        foreach (self::REDACTED_KEYS as $key) {
            unset($data[$key]);
        }

        $data['id'] = (string) $model->getKey();
        $data['version'] = $this->extractVersion($model);

        return $data;
    }
}
