<?php

namespace App\Services\Sync;

use App\Models\AuditLog;
use App\Models\Booking;
use App\Models\GameMatch;
use App\Models\OpenPlaySession;
use App\Models\SyncConflict;
use App\Models\SyncDevice;
use App\Models\SyncOperation;
use App\Models\TenantUser;
use App\Models\Tournament;
use App\Models\User;
use App\Support\Compat\CompetitionView;
use App\Support\Compat\Contract;
use App\Support\Compat\MatchEngine;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class SyncConflictService
{
    /** Conflicts whose change can be tried again through the same checks as a sync. */
    private const RETRYABLE = ['desk', 'open_play_console', 'tournament_console', 'open_play_participant', 'booking'];

    public function __construct(
        private readonly SyncChangeTracker $tracker,
        private readonly SyncPushService $push,
    ) {}

    /**
     * Conflicts the person may review: their own, their venues', the events they run, or
     * every one for an Admin.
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
        [$sessionIds, $tournamentIds] = $this->eventsRunBy($user);

        return SyncConflict::query()
            ->with(['user:id,name', 'syncOperation', 'resolver:id,name'])
            ->when($status !== null && $status !== 'all', fn ($q) => $q->where('status', $status))
            ->when(! $this->isAdmin($user), function ($query) use ($user, $tenantIds, $sessionIds, $tournamentIds): void {
                $query->where(function ($scope) use ($user, $tenantIds, $sessionIds, $tournamentIds): void {
                    $scope->where('user_id', $user->id);
                    if ($tenantIds->isNotEmpty()) {
                        $scope->orWhereIn('tenant_id', $tenantIds);
                    }
                    if ($sessionIds !== []) {
                        $scope->orWhereIn('local_payload->session_id', $sessionIds);
                    }
                    if ($tournamentIds !== []) {
                        $scope->orWhereIn('local_payload->tournament_id', $tournamentIds);
                    }
                });
            })
            ->orderByDesc('created_at')
            ->limit(100)
            ->get();
    }

    /**
     * What the review screen shows for one conflict: what happened, who and which device,
     * both sides, the changes waiting on it, and what the reviewer may do.
     *
     * @return array<string, mixed>
     */
    public function view(SyncConflict $conflict): array
    {
        $operation = $conflict->syncOperation;
        $device = $operation === null ? null : SyncDevice::query()
            ->where('user_id', $operation->user_id)
            ->where('device_id', $operation->device_id)
            ->first();
        $waiting = $operation === null ? collect() : SyncOperation::query()
            ->where('user_id', $operation->user_id)
            ->where('error_code', 'dependency_failed')
            ->where('result_payload->depends_on', (string) $operation->client_operation_id)
            ->orderBy('id')
            ->get();

        return [
            'id' => (string) $conflict->id,
            'entity_type' => $conflict->entity_type,
            'entity_id' => $conflict->entity_id,
            'reason' => $conflict->reason,
            'local_version' => $conflict->local_version,
            'server_version' => $conflict->server_version,
            'local_payload' => $conflict->local_payload,
            'server_payload' => $conflict->server_payload,
            'status' => $conflict->status,
            'resolved_at' => $conflict->resolved_at?->toIso8601String(),
            'resolution_notes' => $conflict->resolution_notes,
            'created_at' => $conflict->created_at?->toIso8601String(),
            'summary' => ConflictDescriber::summary($conflict),
            'reason_text' => ConflictDescriber::reason($conflict->reason),
            'message' => $operation?->error_message,
            'made_by' => $conflict->user === null ? null : ['id' => (string) $conflict->user->id, 'name' => $conflict->user->name],
            'device' => [
                'id' => $conflict->device_id,
                'name' => $device?->device_name,
                'platform' => $device?->platform,
            ],
            'made_at' => $operation?->created_at?->toIso8601String() ?? $conflict->created_at?->toIso8601String(),
            'client_operation_id' => $operation?->client_operation_id,
            'waiting' => $waiting->map(fn (SyncOperation $op): array => [
                'client_operation_id' => $op->client_operation_id,
                'entity_type' => $op->entity_type,
                'summary' => ConflictDescriber::operation($op),
            ])->values()->all(),
            'resolved_by' => $conflict->resolver === null ? null : ['id' => (string) $conflict->resolver->id, 'name' => $conflict->resolver->name],
            'actions' => $this->actionsFor($conflict),
            'needs_note' => $this->needsNote($conflict),
        ];
    }

    /**
     * Settles an open conflict. "retry" sends the change again through every check, as the
     * person who made it; the conflict closes only if it's accepted this time. The others
     * keep what the server has, with a note where money or a booking is involved.
     *
     * @param  array<string, mixed>|null  $mergedPayload
     * @return array{conflict: SyncConflict, retried: list<array<string, mixed>>}
     */
    public function settle(
        User $user,
        SyncConflict $conflict,
        string $resolution,
        ?string $notes = null,
        ?array $mergedPayload = null,
    ): array {
        if (! $this->canResolve($user, $conflict)) {
            throw new AccessDeniedHttpException("You don't have permission to settle this change.");
        }

        if ($conflict->status !== SyncConflict::STATUS_OPEN) {
            throw new ConflictHttpException('This was already settled.');
        }

        if (! in_array($resolution, $this->actionsFor($conflict), true)) {
            throw new AccessDeniedHttpException($resolution === 'apply_local'
                ? "This change can't be applied from here. Try it again instead, so CourtFlex checks it first."
                : "That choice isn't available for this change.");
        }

        if ($this->needsNote($conflict) && in_array($resolution, ['keep_server', 'dismiss'], true) && mb_strlen(trim((string) $notes)) < 3) {
            throw ValidationException::withMessages(['notes' => ['Say what was done instead, for example that the cash was handed back.']]);
        }

        if ($resolution === 'retry') {
            return $this->retry($user, $conflict, $notes);
        }

        return ['conflict' => $this->resolve($user, $conflict, $resolution, $notes, $mergedPayload), 'retried' => []];
    }

    /**
     * @return array{conflict: SyncConflict, retried: list<array<string, mixed>>}
     */
    private function retry(User $user, SyncConflict $conflict, ?string $notes): array
    {
        $operation = $conflict->syncOperation;

        if ($operation === null) {
            throw new ConflictHttpException("The original change isn't stored anymore, so it can't be tried again.");
        }

        $attempts = SyncConflict::query()->where('sync_operation_id', $operation->id)->count();

        try {
            return DB::transaction(function () use ($user, $conflict, $operation, $notes, $attempts): array {
                $outcome = $this->push->retryReviewed($operation, "review{$conflict->id}-{$attempts}-".now()->timestamp);
                $first = $outcome['results'][0] ?? null;

                if (($first['status'] ?? null) !== SyncOperation::STATUS_APPLIED) {
                    // Undo the attempt (and any conflict it recorded); the original stays open.
                    throw new RetryRefused((string) ($first['error_message'] ?? "CourtFlex still couldn't accept this change."));
                }

                $conflict->forceFill([
                    'status' => SyncConflict::STATUS_APPLY_LOCAL,
                    'resolved_by' => $user->id,
                    'resolved_at' => now(),
                    'resolution_notes' => $notes,
                ])->save();

                $retried = array_map(fn (array $result, SyncOperation $op): array => [
                    'client_operation_id' => $op->client_operation_id,
                    'status' => $result['status'] ?? 'failed',
                    'entity_id' => $result['entity_id'] ?? null,
                    'error_message' => $result['error_message'] ?? null,
                ], $outcome['results'], $outcome['operations']);

                $this->audit($user, $conflict, 'retry', $notes, [
                    'applied' => count(array_filter($retried, fn (array $r): bool => $r['status'] === SyncOperation::STATUS_APPLIED)),
                    'waiting' => count($retried) - 1,
                ]);

                return ['conflict' => $conflict->fresh(), 'retried' => $retried];
            });
        } catch (RetryRefused $refused) {
            $this->audit($user, $conflict, 'retry_refused', $notes, ['message' => $refused->getMessage()]);

            throw new ConflictHttpException($refused->getMessage());
        }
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
            throw new AccessDeniedHttpException("You don't have permission to settle this change.");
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
                throw new AccessDeniedHttpException('That time is already booked. Choose another time instead.');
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

            $this->audit($user, $conflict, $resolution, $notes);

            return $conflict->fresh();
        });
    }

    /**
     * What a reviewer may do. Changes CourtFlex replays (desk work, the run console, the
     * draw, bookings) are tried again rather than forced; only booking notes and points
     * can be applied directly, where the older handlers check them.
     *
     * @return list<string>
     */
    public function actionsFor(SyncConflict $conflict): array
    {
        $actions = ['keep_server', 'dismiss'];

        if ($conflict->sync_operation_id !== null && (in_array($conflict->entity_type, self::RETRYABLE, true) || $conflict->reason === 'held_by_other_device')) {
            array_unshift($actions, 'retry');
        }

        $direct = ($conflict->entity_type === 'booking' && $conflict->reason !== 'slot_taken')
            || $conflict->entity_type === 'match_score_event';

        if ($direct) {
            $actions[] = 'apply_local';
        }

        return $actions;
    }

    /** Money taken or a walk-in made at the desk: closing it without applying needs a note. */
    private function needsNote(SyncConflict $conflict): bool
    {
        return $conflict->entity_type === 'desk';
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function audit(User $user, SyncConflict $conflict, string $resolution, ?string $notes, array $extra = []): void
    {
        AuditLog::query()->create([
            'tenant_id' => $conflict->tenant_id,
            'user_id' => $user->id,
            'action' => $resolution === 'retry_refused' ? 'sync.conflict.retry_refused' : 'sync.conflict.resolved',
            'entity_type' => $conflict->entity_type,
            'entity_id' => is_numeric($conflict->entity_id) ? (int) $conflict->entity_id : null,
            'old_values' => ['status' => SyncConflict::STATUS_OPEN, 'conflict_id' => (string) $conflict->id, 'reason' => $conflict->reason],
            'new_values' => ['status' => $conflict->fresh()?->status, 'resolution' => $resolution, 'notes' => $notes, ...$extra],
        ]);
    }

    private function isAdmin(User $user): bool
    {
        return $user->hasRole('admin') || $user->hasRole('sysadmin');
    }

    /**
     * Ids (as text, the way changes carry them) of the sessions and tournaments this person runs.
     *
     * @return array{0: list<string>, 1: list<string>}
     */
    private function eventsRunBy(User $user): array
    {
        $sessions = OpenPlaySession::query()->where('host_id', $user->id)->pluck('id')->map(fn ($id): string => (string) $id)->all();
        $tournaments = Tournament::query()->where('organizer_id', $user->id)->pluck('id')->map(fn ($id): string => (string) $id)->all();

        return [$sessions, $tournaments];
    }

    private function canResolve(User $user, SyncConflict $conflict): bool
    {
        if ($this->isAdmin($user)) {
            return true;
        }

        if ((int) $conflict->user_id === (int) $user->id) {
            return true;
        }

        $payload = $conflict->local_payload ?? [];
        $session = isset($payload['session_id']) && is_numeric($payload['session_id']) ? OpenPlaySession::query()->find((int) $payload['session_id']) : null;
        if ($session !== null && Contract::canManageOpenPlay($session, (int) $user->id)) {
            return true;
        }

        $tournament = isset($payload['tournament_id']) && is_numeric($payload['tournament_id']) ? Tournament::query()->find((int) $payload['tournament_id']) : null;
        if ($tournament !== null && CompetitionView::canManage($tournament, (int) $user->id)) {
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
                if ((int) $match->scorer_id !== (int) $user->id && ! MatchEngine::canManage($match, (int) $user->id)) {
                    throw new AccessDeniedHttpException('Only the scorer or an organizer can score this match.');
                }

                if ($match->status !== 'in_progress') {
                    throw new AccessDeniedHttpException("This match already has a result, so the point can't be added.");
                }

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
