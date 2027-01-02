<?php

namespace App\Services\Sync;

use App\Enums\ParticipantState;
use App\Enums\SessionStatus;
use App\Http\Controllers\Api\V1\Compat\BookingController as CompatBookingController;
use App\Http\Controllers\Api\V1\Compat\MatchController;
use App\Http\Controllers\Api\V1\Compat\OpenPlayController;
use App\Http\Controllers\Api\V1\Compat\TournamentController;
use App\Http\Controllers\Api\V1\OpenPlaySessionController;
use App\Http\Requests\OpenPlay\StoreOpenPlaySessionRequest;
use App\Models\AuditLog;
use App\Models\Booking;
use App\Models\BookingStatusHistory;
use App\Models\Court;
use App\Models\GameMatch;
use App\Models\MatchEvent;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Models\PlayerProfile;
use App\Models\SyncConflict;
use App\Models\SyncDevice;
use App\Models\SyncOperation;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\Tournament;
use App\Models\TournamentMatch;
use App\Models\User;
use App\Services\BookingAvailabilityService;
use App\Support\Compat\CompetitionView;
use App\Support\Compat\Contract;
use App\Support\Compat\MatchEngine;
use App\Support\Compat\TournamentDraw;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

class SyncPushService
{
    public function __construct(
        private readonly BookingAvailabilityService $availability,
        private readonly SyncChangeTracker $tracker,
        private readonly OnlineActionReplayer $online,
        private readonly OfflineHoldService $holds,
    ) {}

    /**
     * Process a batch of offline queued operations with per-operation transactions,
     * idempotency checks, dependency resolution, and conflict detection.
     *
     * @param  list<array<string, mixed>>  $operations
     * @return array<string, mixed>
     */
    /**
     * Tries a reviewed change again, exactly as its device sent it, followed by the changes
     * that waited on it. It runs as the person who made it, from the same device, through
     * every check a sync makes (permission, the event hold, the court, what is owed). Each
     * attempt gets its own ids, so the first attempt's record stays as it was.
     *
     * @return array{results: list<array<string, mixed>>, operations: list<SyncOperation>}
     */
    public function retryReviewed(SyncOperation $parent, string $attempt): array
    {
        $chain = [$parent];
        $seen = [(string) $parent->client_operation_id => true];

        // Changes that failed only because this one wasn't saved, in the order they were made.
        for ($i = 0; $i < count($chain); $i++) {
            $waiting = SyncOperation::query()
                ->where('user_id', $parent->user_id)
                ->where('error_code', 'dependency_failed')
                ->where('result_payload->depends_on', (string) $chain[$i]->client_operation_id)
                ->orderBy('id')
                ->get();

            foreach ($waiting as $child) {
                if (! isset($seen[(string) $child->client_operation_id])) {
                    $seen[(string) $child->client_operation_id] = true;
                    $chain[] = $child;
                }
            }
        }

        // Ids stay within their columns (64 and 100 characters) however long the originals were.
        $renamed = fn (string $id): string => mb_substr($id, 0, 40).'~'.substr(hash('sha256', "{$id}|{$attempt}"), 0, 20);
        $operations = array_map(function (SyncOperation $stored) use ($renamed, $seen): array {
            $dependsOn = $stored->result_payload['depends_on'] ?? null;

            return [
                'id' => $renamed((string) $stored->client_operation_id),
                'idempotency_key' => $renamed((string) $stored->idempotency_key),
                'entity_type' => $stored->entity_type,
                'entity_id' => $stored->entity_id,
                'client_temp_id' => $stored->client_temp_id,
                'operation' => $stored->operation,
                'base_version' => $stored->base_version,
                'depends_on_operation_id' => is_string($dependsOn) && isset($seen[$dependsOn]) ? $renamed($dependsOn) : null,
                'payload' => $stored->payload ?? [],
            ];
        }, $chain);

        $user = User::query()->findOrFail($parent->user_id);
        $outcome = $this->push($user, (string) $parent->device_id, $operations);

        return ['results' => $outcome['results'], 'operations' => $chain];
    }

    public function push(User $user, string $deviceId, array $operations, ?string $ipAddress = null, ?string $userAgent = null): array
    {
        $device = SyncDevice::query()->updateOrCreate(
            ['user_id' => $user->id, 'device_id' => $deviceId],
            ['last_seen_at' => now()],
        );

        if ($device->isRevoked()) {
            throw new AccessDeniedHttpException('This device has been revoked from offline synchronization.');
        }

        /** @var array<string, string> $tempIdMap */
        $tempIdMap = [];
        /** @var array<string, string> $batchOutcomes */
        $batchOutcomes = [];
        $results = [];

        foreach ($operations as $op) {
            $clientOpId = (string) $op['id'];
            $idempotencyKey = (string) $op['idempotency_key'];
            $entityType = (string) $op['entity_type'];
            $operationType = strtoupper((string) $op['operation']);
            $clientTempId = isset($op['client_temp_id']) && $op['client_temp_id'] !== '' ? (string) $op['client_temp_id'] : null;
            $dependsOn = isset($op['depends_on_operation_id']) && $op['depends_on_operation_id'] !== ''
                ? (string) $op['depends_on_operation_id']
                : null;

            // 1. Idempotency check (must never duplicate previously accepted operations)
            $existing = SyncOperation::query()->where('idempotency_key', $idempotencyKey)->first();
            if ($existing !== null) {
                if ((int) $existing->user_id !== (int) $user->id) {
                    $results[] = [
                        'id' => $clientOpId,
                        'idempotency_key' => $idempotencyKey,
                        'status' => SyncOperation::STATUS_REJECTED,
                        'duplicate' => false,
                        'error_code' => 'idempotency_key_conflict',
                        'error_message' => 'Idempotency key belongs to another account.',
                    ];
                    $batchOutcomes[$clientOpId] = SyncOperation::STATUS_REJECTED;

                    continue;
                }

                if ($existing->client_temp_id !== null && $existing->entity_id !== null) {
                    $tempIdMap[$existing->client_temp_id] = $existing->entity_id;
                }

                $batchOutcomes[$clientOpId] = $existing->status;
                $results[] = array_merge($existing->result_payload ?? [
                    'id' => $clientOpId,
                    'idempotency_key' => $idempotencyKey,
                    'status' => $existing->status,
                    'entity_type' => $existing->entity_type,
                    'entity_id' => $existing->entity_id,
                    'error_code' => $existing->error_code,
                    'error_message' => $existing->error_message,
                ], ['duplicate' => true]);

                continue;
            }

            // 2. Dependency check: never apply child operation if parent failed
            if ($dependsOn !== null && $this->hasDependencyFailed($user, $dependsOn, $batchOutcomes)) {
                $record = $this->storeOperation(
                    user: $user,
                    deviceId: $deviceId,
                    op: $op,
                    status: SyncOperation::STATUS_FAILED,
                    entityId: $op['entity_id'] ?? null,
                    errorCode: 'dependency_failed',
                    errorMessage: "An earlier change this one depends on wasn't saved.",
                );
                $batchOutcomes[$clientOpId] = SyncOperation::STATUS_FAILED;
                $results[] = $this->formatResult($record, $clientOpId);

                continue;
            }

            // 3. Resolve temp IDs from earlier operations in this batch or prior syncs
            $resolvedEntityId = $this->resolveTempId($user, isset($op['entity_id']) ? (string) $op['entity_id'] : null, $tempIdMap);
            $payload = $this->resolvePayloadTempIds($user, is_array($op['payload'] ?? null) ? $op['payload'] : [], $tempIdMap);
            $baseVersion = isset($op['base_version']) && $op['base_version'] !== null ? (int) $op['base_version'] : null;

            // 4. Execute operation inside its own DB transaction (partial batch success)
            $outcome = $this->executeOperation(
                user: $user,
                deviceId: $deviceId,
                op: $op,
                entityType: $entityType,
                operationType: $operationType,
                entityId: $resolvedEntityId,
                clientTempId: $clientTempId,
                baseVersion: $baseVersion,
                payload: $payload,
                ipAddress: $ipAddress,
                userAgent: $userAgent,
            );

            if ($outcome['status'] === SyncOperation::STATUS_APPLIED && $clientTempId !== null && ! empty($outcome['entity_id'])) {
                $tempIdMap[$clientTempId] = (string) $outcome['entity_id'];
            }

            $batchOutcomes[$clientOpId] = (string) $outcome['status'];
            $results[] = $outcome;
        }

        return [
            'device_id' => $deviceId,
            'server_time' => now()->toIso8601String(),
            'latest_sequence' => $this->tracker->latestSequence(),
            'id_mappings' => $tempIdMap,
            'results' => $results,
        ];
    }

    /**
     * @param  array<string, mixed>  $op
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function executeOperation(
        User $user,
        string $deviceId,
        array $op,
        string $entityType,
        string $operationType,
        ?string $entityId,
        ?string $clientTempId,
        ?int $baseVersion,
        array $payload,
        ?string $ipAddress,
        ?string $userAgent,
    ): array {
        $clientOpId = (string) $op['id'];

        try {
            return SyncChangeTracker::withoutAutoTracking(fn (): array => DB::transaction(function () use (
                $user,
                $deviceId,
                $op,
                $clientOpId,
                $entityType,
                $operationType,
                $entityId,
                $clientTempId,
                $baseVersion,
                $payload,
                $ipAddress,
                $userAgent
            ): array {
                // Another device runs this event offline: keep the change for review, don't apply it.
                if ($held = $this->heldByAnotherDevice($user, $deviceId, $op, $entityType, $operationType, $entityId, $baseVersion, $payload)) {
                    return $held;
                }

                return match ($entityType) {
                    'booking' => $this->handleBooking($user, $deviceId, $op, $operationType, $entityId, $clientTempId, $baseVersion, $payload, $ipAddress, $userAgent),
                    'match' => $this->handleMatch($user, $deviceId, $op, $operationType, $entityId, $clientTempId, $payload),
                    'match_score_event' => $this->handleMatchScoreEvent($user, $deviceId, $op, $entityId, $baseVersion, $payload),
                    'match_result' => $this->handleMatchResult($user, $deviceId, $op, $entityId, $baseVersion, $payload),
                    'open_play_session' => $this->handleOpenPlaySession($user, $deviceId, $op, $operationType, $entityId, $clientTempId, $baseVersion, $payload),
                    'open_play_participant' => $this->handleOpenPlayParticipant($user, $deviceId, $op, $operationType, $entityId, $baseVersion, $payload),
                    'open_play_console' => $this->handleOpenPlayConsole($user, $deviceId, $op, $clientTempId, $payload),
                    'tournament_console' => $this->handleTournamentConsole($user, $deviceId, $op, $payload),
                    'desk' => $this->handleDesk($user, $deviceId, $op, $payload),
                    'open_play_match' => $this->handleOpenPlayMatch($user, $deviceId, $op, $entityId, $baseVersion, $payload),
                    'tournament' => $this->handleTournament($user, $deviceId, $op, $operationType, $entityId, $clientTempId, $baseVersion, $payload),
                    'tournament_match' => $this->handleTournamentMatch($user, $deviceId, $op, $entityId, $baseVersion, $payload),
                    'court' => $this->handleCourt($user, $deviceId, $op, $entityId, $baseVersion, $payload),
                    'player_profile' => $this->handlePlayerProfile($user, $deviceId, $op, $baseVersion, $payload),
                    'payment', 'subscription' => $this->rejectOfflinePaymentMutation($user, $deviceId, $op, $entityType, $entityId, $ipAddress, $userAgent),
                    default => $this->rejectUnsupportedEntity($user, $deviceId, $op, $entityType, $entityId, $clientOpId),
                };
            }));
        } catch (\Throwable $e) {
            report($e);

            $record = $this->storeOperation(
                user: $user,
                deviceId: $deviceId,
                op: $op,
                status: SyncOperation::STATUS_FAILED,
                entityId: $entityId,
                errorCode: 'server_error',
                errorMessage: "This change couldn't be saved. Refresh to see the latest status, then make it again.",
            );

            return $this->formatResult($record, $clientOpId);
        }
    }

    /**
     * @param  array<string, mixed>  $op
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function handleBooking(
        User $user,
        string $deviceId,
        array $op,
        string $operationType,
        ?string $entityId,
        ?string $clientTempId,
        ?int $baseVersion,
        array $payload,
        ?string $ipAddress,
        ?string $userAgent,
    ): array {
        $clientOpId = (string) $op['id'];

        if ($operationType === 'CREATE') {
            $courtId = (int) ($payload['court_id'] ?? 0);
            $court = Court::query()->with(['tenant'])->find($courtId);

            if ($court === null || ! $court->is_active || $court->tenant_id === null) {
                $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_REJECTED, null, 'court_unavailable', "This court isn't available anymore.");

                return $this->formatResult($record, $clientOpId);
            }

            if (isset($payload['tenant_id']) && (int) $payload['tenant_id'] !== (int) $court->tenant_id) {
                $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_REJECTED, null, 'unauthorized_club', "This court isn't part of that venue.");

                return $this->formatResult($record, $clientOpId);
            }

            $startsAt = Carbon::parse((string) ($payload['starts_at'] ?? ''));
            $endsAt = Carbon::parse((string) ($payload['ends_at'] ?? ''));
            $timezone = $court->tenant?->getAttributes()['timezone'] ?? 'Asia/Manila';

            // The court row stays locked until this is saved, so two bookings can't take the same time.
            Court::query()->lockForUpdate()->find($court->id);

            $existingOverlap = Booking::query()
                ->where('court_id', $court->id)
                ->whereIn('status', ['pending', 'confirmed'])
                ->where('starts_at', '<', $endsAt->copy()->utc())
                ->where('ends_at', '>', $startsAt->copy()->utc())
                ->lockForUpdate()
                ->first();

            $available = $existingOverlap === null
                && $this->availability->isAvailable($court, $startsAt, $endsAt, null, $timezone);

            if (! $available) {
                $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_CONFLICT, $clientTempId, 'slot_taken', 'The requested court schedule is no longer available.');
                $conflict = SyncConflict::query()->create([
                    'user_id' => $user->id,
                    'device_id' => $deviceId,
                    'tenant_id' => $court->tenant_id,
                    'sync_operation_id' => $record->id,
                    'entity_type' => 'booking',
                    'entity_id' => $clientTempId ?? $clientOpId,
                    'reason' => 'slot_taken',
                    'local_version' => 1,
                    'server_version' => (int) ($existingOverlap?->getAttributes()['version'] ?? 1),
                    'local_payload' => $payload,
                    'server_payload' => [
                        'court_id' => (string) $court->id,
                        'starts_at' => $startsAt->toIso8601String(),
                        'ends_at' => $endsAt->toIso8601String(),
                        'available' => false,
                    ],
                    'status' => SyncConflict::STATUS_OPEN,
                ]);

                return $this->formatResult($record, $clientOpId, conflictId: (string) $conflict->id);
            }

            $hours = max(0.5, $startsAt->diffInMinutes($endsAt) / 60);
            $hourlyRate = (float) ($court->hourly_rate ?? 0);
            $totalAmount = number_format($hours * $hourlyRate, 2, '.', '');

            // Offline booking requests ALWAYS start as provisional 'pending' — never auto-confirmed.
            $booking = Booking::query()->create([
                'tenant_id' => $court->tenant_id,
                'court_id' => $court->id,
                'user_id' => $user->id,
                'created_by' => $user->id,
                'booking_reference' => 'CF-'.strtoupper(Str::random(8)),
                'starts_at' => $startsAt->copy()->utc(),
                'ends_at' => $endsAt->copy()->utc(),
                'total_amount' => $totalAmount,
                'status' => 'pending',
                'source' => 'player_app',
                'payment_method' => in_array($payload['payment_method'] ?? '', ['gcash', 'maya', 'pay_at_court', 'cash'], true)
                    ? (string) $payload['payment_method']
                    : 'pay_at_court',
                'hold_expires_at' => now()->addMinutes(30),
                'notes' => isset($payload['notes']) ? mb_substr(trim((string) $payload['notes']), 0, 300) : null,
            ]);

            BookingStatusHistory::query()->create([
                'booking_id' => $booking->id,
                'from_status' => null,
                'to_status' => 'pending',
                'changed_by' => $user->id,
                'reason' => 'Created via offline sync (provisional pending confirmation).',
            ]);

            $this->logAudit($user, $court->tenant_id, 'sync.booking.created', 'booking', $booking->id, null, [
                'status' => 'pending',
                'device_id' => $deviceId,
            ], $ipAddress, $userAgent);

            $snapshot = [
                'id' => (string) $booking->id,
                'tenant_id' => (string) $booking->tenant_id,
                'court_id' => (string) $booking->court_id,
                'user_id' => (string) $booking->user_id,
                'booking_reference' => $booking->booking_reference,
                'starts_at' => $booking->starts_at?->toIso8601String(),
                'ends_at' => $booking->ends_at?->toIso8601String(),
                'total_amount' => (string) $booking->total_amount,
                'status' => $booking->status,
                'notes' => $booking->notes,
                'version' => 1,
            ];

            $this->tracker->recordUpsert('booking', $booking->id, (int) $booking->tenant_id, (int) $user->id, 1, $snapshot, $deviceId);

            $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_APPLIED, (string) $booking->id, resultData: $snapshot, serverVersion: 1);

            return $this->formatResult($record, $clientOpId, serverData: $snapshot, serverVersion: 1);
        }

        // UPDATE or DELETE (cancel)
        $booking = Booking::query()->lockForUpdate()->find((int) $entityId);
        if ($booking === null) {
            $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_CONFLICT, $entityId, 'record_deleted', 'This booking was removed.');
            $conflict = SyncConflict::query()->create([
                'user_id' => $user->id,
                'device_id' => $deviceId,
                'sync_operation_id' => $record->id,
                'entity_type' => 'booking',
                'entity_id' => (string) $entityId,
                'reason' => 'record_deleted',
                'local_version' => $baseVersion,
                'server_version' => null,
                'local_payload' => $payload,
                'server_payload' => ['deleted' => true],
                'status' => SyncConflict::STATUS_OPEN,
            ]);

            return $this->formatResult($record, $clientOpId, conflictId: (string) $conflict->id);
        }

        if (! $this->canManageBooking($user, $booking)) {
            $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_REJECTED, (string) $booking->id, 'unauthorized', "You don't have permission to change this booking.");

            return $this->formatResult($record, $clientOpId);
        }

        $currentVersion = (int) ($booking->getAttributes()['version'] ?? 1);
        if ($baseVersion !== null && $baseVersion < $currentVersion) {
            $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_CONFLICT, (string) $booking->id, 'version_mismatch', 'Booking was updated on another device.');
            $conflict = SyncConflict::query()->create([
                'user_id' => $user->id,
                'device_id' => $deviceId,
                'tenant_id' => $booking->tenant_id,
                'sync_operation_id' => $record->id,
                'entity_type' => 'booking',
                'entity_id' => (string) $booking->id,
                'reason' => 'version_mismatch',
                'local_version' => $baseVersion,
                'server_version' => $currentVersion,
                'local_payload' => $payload,
                'server_payload' => [
                    'id' => (string) $booking->id,
                    'status' => $booking->status,
                    'notes' => $booking->notes,
                    'starts_at' => $booking->starts_at?->toIso8601String(),
                    'ends_at' => $booking->ends_at?->toIso8601String(),
                    'version' => $currentVersion,
                ],
                'status' => SyncConflict::STATUS_OPEN,
            ]);

            return $this->formatResult($record, $clientOpId, conflictId: (string) $conflict->id);
        }

        $newVersion = $currentVersion + 1;
        $oldStatus = $booking->status;

        if ($operationType === 'DELETE' || ($payload['status'] ?? null) === 'cancelled') {
            if (! in_array($booking->status, ['pending', 'confirmed'], true)) {
                $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_REJECTED, (string) $booking->id, 'invalid_status', 'This booking can no longer be cancelled.');

                return $this->formatResult($record, $clientOpId);
            }

            $booking->status = 'cancelled';
            $booking->setAttribute('version', $newVersion);
            $booking->save();

            BookingStatusHistory::query()->create([
                'booking_id' => $booking->id,
                'from_status' => $oldStatus,
                'to_status' => 'cancelled',
                'changed_by' => $user->id,
                'reason' => (string) ($payload['reason'] ?? 'Cancelled via offline sync.'),
            ]);
        } else {
            if (array_key_exists('notes', $payload)) {
                $booking->notes = $payload['notes'] !== null ? mb_substr(trim((string) $payload['notes']), 0, 300) : null;
            }
            $booking->setAttribute('version', $newVersion);
            $booking->save();
        }

        $snapshot = [
            'id' => (string) $booking->id,
            'tenant_id' => (string) $booking->tenant_id,
            'court_id' => (string) $booking->court_id,
            'status' => $booking->status,
            'notes' => $booking->notes,
            'version' => $newVersion,
        ];

        $this->tracker->recordUpsert('booking', $booking->id, (int) $booking->tenant_id, (int) $booking->user_id, $newVersion, $snapshot, $deviceId);
        $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_APPLIED, (string) $booking->id, resultData: $snapshot, serverVersion: $newVersion);

        return $this->formatResult($record, $clientOpId, serverData: $snapshot, serverVersion: $newVersion);
    }

    /**
     * @param  array<string, mixed>  $op
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function handleMatch(
        User $user,
        string $deviceId,
        array $op,
        string $operationType,
        ?string $entityId,
        ?string $clientTempId,
        array $payload,
    ): array {
        $clientOpId = (string) $op['id'];

        if ($operationType !== 'CREATE') {
            $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_REJECTED, $entityId, 'unsupported_operation', "This change to a match can't be saved offline.");

            return $this->formatResult($record, $clientOpId);
        }

        // Older app versions send the sides as one list of two teams.
        $teams = is_array($payload['teams'] ?? null) ? array_values($payload['teams']) : [];
        $response = $this->online->run($user, [
            ...$payload,
            'team_a' => $payload['team_a'] ?? $payload['team_0'] ?? $teams[0] ?? [],
            'team_b' => $payload['team_b'] ?? $payload['team_1'] ?? $teams[1] ?? [],
            'first_serving' => $payload['first_serving'] ?? 0,
        ], fn (Request $request): JsonResponse => app(MatchController::class)->store($request));

        if ($response->getStatusCode() >= 400) {
            return $this->refused($user, $deviceId, $op, null, $response, null, $payload);
        }

        $match = GameMatch::query()->findOrFail((int) $response->getData(true)['data']['id']);
        $snapshot = [
            'id' => (string) $match->id,
            'status' => $match->status,
            'score' => $match->score,
            'version' => 1,
        ];

        $this->tracker->recordUpsert('match', $match->id, $match->venue_id ? (int) $match->venue_id : null, (int) $user->id, 1, $snapshot, $deviceId);
        $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_APPLIED, (string) $match->id, resultData: $snapshot, serverVersion: 1);

        return $this->formatResult($record, $clientOpId, serverData: $snapshot, serverVersion: 1);
    }

    /**
     * @param  array<string, mixed>  $op
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function handleMatchScoreEvent(
        User $user,
        string $deviceId,
        array $op,
        ?string $entityId,
        ?int $baseVersion,
        array $payload,
    ): array {
        $clientOpId = (string) $op['id'];
        $matchId = (int) ($payload['match_id'] ?? $entityId ?? 0);
        $match = GameMatch::query()->with(['players'])->lockForUpdate()->find($matchId);

        if ($match === null) {
            $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_REJECTED, (string) $matchId, 'not_found', 'Match not found.');

            return $this->formatResult($record, $clientOpId);
        }

        if (! $this->canScoreMatch($user, $match)) {
            $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_REJECTED, (string) $match->id, 'unauthorized', 'You are not authorized to score this match.');

            return $this->formatResult($record, $clientOpId);
        }

        $eventUuid = (string) ($payload['event_uuid'] ?? $op['idempotency_key']);
        $existingEvent = MatchEvent::query()
            ->where('match_id', $match->id)
            ->where('event_uuid', $eventUuid)
            ->first();

        $currentVersion = (int) ($match->getAttributes()['version'] ?? 1);
        // The app counts taps (the match's `version` in its details), so compare taps:
        // scoring online never moves the version column.
        $currentTaps = MatchEvent::query()->where('match_id', $match->id)->count();

        // Points queued on one device share the version they started from, so only
        // count changes that came from somewhere else.
        $ownPoints = $baseVersion === null ? 0 : $this->pointsAppliedFrom($user, $deviceId, $match, $baseVersion);

        if ($existingEvent === null && $baseVersion !== null && $baseVersion + $ownPoints < $currentTaps) {
            $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_CONFLICT, (string) $match->id, 'score_divergence', 'Concurrent score updates detected on this match.');
            $conflict = SyncConflict::query()->create([
                'user_id' => $user->id,
                'device_id' => $deviceId,
                'tenant_id' => $match->venue_id,
                'sync_operation_id' => $record->id,
                'entity_type' => 'match_score_event',
                'entity_id' => (string) $match->id,
                'reason' => 'score_divergence',
                'local_version' => $baseVersion,
                'server_version' => $currentTaps,
                'local_payload' => $payload,
                'server_payload' => [
                    'match_id' => (string) $match->id,
                    'score' => $match->score,
                    'status' => $match->status,
                    'version' => $currentVersion,
                ],
                'status' => SyncConflict::STATUS_OPEN,
            ]);

            return $this->formatResult($record, $clientOpId, conflictId: (string) $conflict->id);
        }

        $response = $this->online->run($user, [
            'event_uuid' => $eventUuid,
            'winner' => $payload['winner'] ?? null,
        ], function (Request $request) use ($match, $payload): JsonResponse {
            $controller = app(MatchController::class);

            if ($match->status === 'scheduled') {
                $controller->start($request, $match);
            }

            return ($payload['type'] ?? 'rally') === 'undo'
                ? $controller->undo($request, $match)
                : $controller->score($request, $match);
        });

        if ($response->getStatusCode() >= 400) {
            return $this->refused($user, $deviceId, $op, (string) $match->id, $response, $match->venue_id, $payload, [
                'match_id' => (string) $match->id,
                'score' => $match->score,
                'status' => $match->status,
                'version' => $currentVersion,
            ]);
        }

        $match->refresh();

        $newVersion = $existingEvent === null ? $currentVersion + 1 : $currentVersion;
        $match->setAttribute('version', $newVersion);
        $match->save();

        $snapshot = [
            'id' => (string) $match->id,
            'status' => $match->status,
            'score' => $match->score,
            'winner_side' => $match->winner_side,
            'event_uuid' => $eventUuid,
            'version' => $newVersion,
        ];

        $this->tracker->recordUpsert('match', $match->id, $match->venue_id ? (int) $match->venue_id : null, (int) $user->id, $newVersion, $snapshot, $deviceId);
        $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_APPLIED, (string) $match->id, resultData: $snapshot, serverVersion: $newVersion);

        return $this->formatResult($record, $clientOpId, serverData: $snapshot, serverVersion: $newVersion);
    }

    /**
     * @param  array<string, mixed>  $op
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function handleMatchResult(
        User $user,
        string $deviceId,
        array $op,
        ?string $entityId,
        ?int $baseVersion,
        array $payload,
    ): array {
        $clientOpId = (string) $op['id'];
        $match = GameMatch::query()->with(['players'])->lockForUpdate()->find((int) $entityId);

        if ($match === null) {
            $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_REJECTED, $entityId, 'not_found', 'Match not found.');

            return $this->formatResult($record, $clientOpId);
        }

        if (! $this->canScoreMatch($user, $match)) {
            $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_REJECTED, (string) $match->id, 'unauthorized', 'Not authorized to submit match result.');

            return $this->formatResult($record, $clientOpId);
        }

        $currentVersion = (int) ($match->getAttributes()['version'] ?? 1);
        $currentTaps = MatchEvent::query()->where('match_id', $match->id)->count();
        $ownPoints = $baseVersion === null ? 0 : $this->pointsAppliedFrom($user, $deviceId, $match, $baseVersion);
        $isFinished = in_array($match->status, ['completed', 'voided'], true);

        if (! $isFinished && $baseVersion !== null && $baseVersion + $ownPoints < $currentTaps) {
            $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_CONFLICT, (string) $match->id, 'version_mismatch', 'This match changed before your result arrived. Open it to see the latest score.');
            $conflict = SyncConflict::query()->create([
                'user_id' => $user->id,
                'device_id' => $deviceId,
                'tenant_id' => $match->venue_id,
                'sync_operation_id' => $record->id,
                'entity_type' => 'match_result',
                'entity_id' => (string) $match->id,
                'reason' => 'version_mismatch',
                'local_version' => $baseVersion,
                'server_version' => $currentTaps,
                'local_payload' => $payload,
                'server_payload' => [
                    'id' => (string) $match->id,
                    'status' => $match->status,
                    'score' => $match->score,
                    'version' => $currentVersion,
                ],
                'status' => SyncConflict::STATUS_OPEN,
            ]);

            return $this->formatResult($record, $clientOpId, conflictId: (string) $conflict->id);
        }

        $response = $this->online->run($user, [
            'winner' => $payload['winner_side'] ?? $payload['winner'] ?? null,
            'score' => $payload['score'] ?? null,
        ], function (Request $request) use ($match): JsonResponse {
            $controller = app(MatchController::class);

            if ($match->status === 'scheduled') {
                $controller->start($request, $match);
            }

            return $controller->submit($request, $match);
        });

        if ($response->getStatusCode() >= 400) {
            return $this->refused($user, $deviceId, $op, (string) $match->id, $response, $match->venue_id, $payload, [
                'id' => (string) $match->id,
                'status' => $match->status,
                'score' => $match->score,
                'version' => $currentVersion,
            ]);
        }

        $match->refresh();
        $newVersion = $currentVersion + 1;
        $match->setAttribute('version', $newVersion);
        $match->save();

        $snapshot = [
            'id' => (string) $match->id,
            'status' => $match->status,
            'score' => $match->score,
            'winner_side' => $match->winner_side,
            'version' => $newVersion,
        ];

        $this->tracker->recordUpsert('match', $match->id, $match->venue_id ? (int) $match->venue_id : null, (int) $user->id, $newVersion, $snapshot, $deviceId);
        $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_APPLIED, (string) $match->id, resultData: $snapshot, serverVersion: $newVersion);

        return $this->formatResult($record, $clientOpId, serverData: $snapshot, serverVersion: $newVersion);
    }

    /**
     * @param  array<string, mixed>  $op
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function handleOpenPlayParticipant(
        User $user,
        string $deviceId,
        array $op,
        string $operationType,
        ?string $entityId,
        ?int $baseVersion,
        array $payload,
    ): array {
        $clientOpId = (string) $op['id'];
        $sessionId = (int) ($payload['session_id'] ?? 0);
        $session = OpenPlaySession::query()->lockForUpdate()->find($sessionId);

        if ($session === null) {
            $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_REJECTED, $entityId, 'not_found', 'This session was removed.');

            return $this->formatResult($record, $clientOpId);
        }

        if ($operationType === 'CREATE') {
            $targetUserId = (int) ($payload['user_id'] ?? $user->id);
            $existing = OpenPlayParticipant::query()
                ->where('open_play_session_id', $session->id)
                ->where('user_id', $targetUserId)
                ->where('status', '!=', 'cancelled')
                ->first();

            if ($existing === null) {
                $response = $this->online->run(
                    $user,
                    ['player_id' => $targetUserId],
                    fn (Request $request): JsonResponse => $targetUserId === (int) $user->id
                        ? app(OpenPlaySessionController::class)->register($request, $session)
                        : app(OpenPlayController::class)->addParticipant($request, $session),
                );

                if ($response->getStatusCode() >= 400) {
                    return $this->refused($user, $deviceId, $op, null, $response, $session->tenant_id, $payload);
                }
            } elseif ($targetUserId !== (int) $user->id && ! Contract::canManageOpenPlay($session, (int) $user->id)) {
                $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_REJECTED, null, 'unauthorized', 'Not authorized to register another participant.');

                return $this->formatResult($record, $clientOpId);
            }

            $participant = $existing ?? OpenPlayParticipant::query()
                ->where('open_play_session_id', $session->id)
                ->where('user_id', $targetUserId)
                ->firstOrFail();

            $snapshot = [
                'id' => (string) $participant->id,
                'session_id' => (string) $session->id,
                'user_id' => (string) $targetUserId,
                'status' => $participant->status,
                'check_in_status' => $participant->check_in_status,
                'waitlist_position' => $participant->waitlist_position,
                'version' => 1,
            ];

            $this->tracker->recordUpsert('open_play_participant', $participant->id, $session->tenant_id ? (int) $session->tenant_id : null, $targetUserId, 1, $snapshot, $deviceId);
            $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_APPLIED, (string) $participant->id, resultData: $snapshot, serverVersion: 1);

            return $this->formatResult($record, $clientOpId, serverData: $snapshot, serverVersion: 1);
        }

        $participant = OpenPlayParticipant::query()
            ->where('open_play_session_id', $session->id)
            ->lockForUpdate()
            ->find((int) $entityId);
        if ($participant === null) {
            $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_REJECTED, $entityId, 'not_found', 'This player is no longer in the session.');

            return $this->formatResult($record, $clientOpId);
        }

        $isManager = Contract::canManageOpenPlay($session, (int) $user->id);
        $isLeaving = $operationType === 'DELETE' || in_array($payload['status'] ?? null, ['withdrawn', 'cancelled'], true);

        // A player can leave. Check-in and the queue belong to the host.
        if (! $isManager && ! ($isLeaving && (int) $participant->user_id === (int) $user->id)) {
            $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_REJECTED, (string) $participant->id, 'unauthorized', 'Not authorized to update this participant.');

            return $this->formatResult($record, $clientOpId);
        }

        $currentVersion = (int) ($participant->getAttributes()['version'] ?? 1);
        if ($baseVersion !== null && $baseVersion < $currentVersion) {
            $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_CONFLICT, (string) $participant->id, 'version_mismatch', "This player's status was changed on another device.");
            $conflict = SyncConflict::query()->create([
                'user_id' => $user->id,
                'device_id' => $deviceId,
                'tenant_id' => $session->tenant_id,
                'sync_operation_id' => $record->id,
                'entity_type' => 'open_play_participant',
                'entity_id' => (string) $participant->id,
                'reason' => 'version_mismatch',
                'local_version' => $baseVersion,
                'server_version' => $currentVersion,
                'local_payload' => $payload,
                'server_payload' => [
                    'id' => (string) $participant->id,
                    'status' => $participant->status,
                    'check_in_status' => $participant->check_in_status,
                    'version' => $currentVersion,
                ],
                'status' => SyncConflict::STATUS_OPEN,
            ]);

            return $this->formatResult($record, $clientOpId, conflictId: (string) $conflict->id);
        }

        $response = $this->online->run(
            $user,
            [],
            fn (Request $request): JsonResponse => $this->updateParticipant($request, $session, $participant, $payload, $isManager, $isLeaving),
        );

        if ($response->getStatusCode() >= 400) {
            return $this->refused($user, $deviceId, $op, (string) $participant->id, $response, $session->tenant_id, $payload, [
                'id' => (string) $participant->id,
                'status' => $participant->status,
                'check_in_status' => $participant->check_in_status,
                'version' => $currentVersion,
            ]);
        }

        $newVersion = $currentVersion + 1;
        $participant->refresh();
        $participant->setAttribute('version', $newVersion);
        $participant->save();

        $snapshot = [
            'id' => (string) $participant->id,
            'session_id' => (string) $session->id,
            'user_id' => $participant->playerKey(),
            'status' => $participant->status,
            'check_in_status' => $participant->check_in_status,
            'queue_state' => $participant->queue_state,
            'version' => $newVersion,
        ];

        $this->tracker->recordUpsert('open_play_participant', $participant->id, $session->tenant_id ? (int) $session->tenant_id : null, $participant->contactId(), $newVersion, $snapshot, $deviceId);
        $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_APPLIED, (string) $participant->id, resultData: $snapshot, serverVersion: $newVersion);

        return $this->formatResult($record, $clientOpId, serverData: $snapshot, serverVersion: $newVersion);
    }

    /**
     * @param  array<string, mixed>  $op
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function handleOpenPlayMatch(
        User $user,
        string $deviceId,
        array $op,
        ?string $entityId,
        ?int $baseVersion,
        array $payload,
    ): array {
        $clientOpId = (string) $op['id'];
        $match = OpenPlayMatch::query()->with(['session'])->lockForUpdate()->find((int) $entityId);

        if ($match === null || $match->session === null) {
            $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_REJECTED, $entityId, 'not_found', 'This match was removed.');

            return $this->formatResult($record, $clientOpId);
        }

        $session = $match->session;
        $authorized = Contract::canManageOpenPlay($session, (int) $user->id);

        if (! $authorized) {
            $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_REJECTED, (string) $match->id, 'unauthorized', 'Not authorized to update Open Play match results.');

            return $this->formatResult($record, $clientOpId);
        }

        $currentVersion = (int) ($match->getAttributes()['version'] ?? 1);
        $before = [
            'id' => (string) $match->id,
            'status' => $match->status,
            'score' => $match->score,
            'winner_side' => $match->winner_side,
            'version' => $currentVersion,
        ];

        if ($baseVersion !== null && $baseVersion < $currentVersion) {
            $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_CONFLICT, (string) $match->id, 'version_mismatch', 'Open Play match result changed on another device.');
            $conflict = SyncConflict::query()->create([
                'user_id' => $user->id,
                'device_id' => $deviceId,
                'tenant_id' => $session->tenant_id,
                'sync_operation_id' => $record->id,
                'entity_type' => 'open_play_match',
                'entity_id' => (string) $match->id,
                'reason' => 'version_mismatch',
                'local_version' => $baseVersion,
                'server_version' => $currentVersion,
                'local_payload' => $payload,
                'server_payload' => [
                    'id' => (string) $match->id,
                    'status' => $match->status,
                    'score' => $match->score,
                    'winner_side' => $match->winner_side,
                    'version' => $currentVersion,
                ],
                'status' => SyncConflict::STATUS_OPEN,
            ]);

            return $this->formatResult($record, $clientOpId, conflictId: (string) $conflict->id);
        }

        $response = $this->online->run(
            $user,
            array_filter([
                'court_id' => $payload['court_id'] ?? null,
                'score' => $payload['score'] ?? null,
                'winner_side' => $payload['winner_side'] ?? null,
            ], fn (mixed $value): bool => $value !== null),
            fn (Request $request): JsonResponse => $this->updateOpenPlayMatch($request, $session, $match, $payload),
        );

        if ($response->getStatusCode() >= 400) {
            return $this->refused($user, $deviceId, $op, (string) $match->id, $response, $session->tenant_id, $payload, $before);
        }

        $newVersion = $currentVersion + 1;
        $match->refresh();
        $match->version = $newVersion;
        $match->save();

        $snapshot = [
            'id' => (string) $match->id,
            'session_id' => (string) $session->id,
            'court_id' => $match->court_id !== null ? (string) $match->court_id : null,
            'status' => $match->status,
            'score' => $match->score,
            'winner_side' => $match->winner_side,
            'version' => $newVersion,
        ];

        $this->tracker->recordUpsert('open_play_match', $match->id, $session->tenant_id ? (int) $session->tenant_id : null, (int) $user->id, $newVersion, $snapshot, $deviceId);
        $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_APPLIED, (string) $match->id, resultData: $snapshot, serverVersion: $newVersion);

        return $this->formatResult($record, $clientOpId, serverData: $snapshot, serverVersion: $newVersion);
    }

    /**
     * @param  array<string, mixed>  $op
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function handleTournamentMatch(
        User $user,
        string $deviceId,
        array $op,
        ?string $entityId,
        ?int $baseVersion,
        array $payload,
    ): array {
        $clientOpId = (string) $op['id'];
        $tm = TournamentMatch::query()->with(['tournament'])->lockForUpdate()->find((int) $entityId);

        if ($tm === null || $tm->tournament === null) {
            $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_REJECTED, $entityId, 'not_found', 'This match was removed.');

            return $this->formatResult($record, $clientOpId);
        }

        $tournament = $tm->tournament;
        $authorized = CompetitionView::canManage($tournament, (int) $user->id);

        if (! $authorized) {
            $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_REJECTED, (string) $tm->id, 'unauthorized', 'Not authorized to update tournament results.');

            return $this->formatResult($record, $clientOpId);
        }

        if ($tournament->status !== 'in_progress') {
            $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_REJECTED, (string) $tm->id, 'invalid_tournament_status', 'Tournament is not currently in progress.');

            return $this->formatResult($record, $clientOpId);
        }

        $currentVersion = (int) ($tm->getAttributes()['version'] ?? 1);
        if ($baseVersion !== null && $baseVersion < $currentVersion) {
            $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_CONFLICT, (string) $tm->id, 'version_mismatch', 'Tournament match was updated on another device.');
            $conflict = SyncConflict::query()->create([
                'user_id' => $user->id,
                'device_id' => $deviceId,
                'tenant_id' => $tournament->tenant_id,
                'sync_operation_id' => $record->id,
                'entity_type' => 'tournament_match',
                'entity_id' => (string) $tm->id,
                'reason' => 'version_mismatch',
                'local_version' => $baseVersion,
                'server_version' => $currentVersion,
                'local_payload' => $payload,
                'server_payload' => [
                    'id' => (string) $tm->id,
                    'status' => $tm->status,
                    'version' => $currentVersion,
                ],
                'status' => SyncConflict::STATUS_OPEN,
            ]);

            return $this->formatResult($record, $clientOpId, conflictId: (string) $conflict->id);
        }

        // The status follows the match being played. Setting it alone would finish
        // a match with no winner and stop the draw.
        if (isset($payload['status']) && $payload['status'] !== $tm->status) {
            $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_REJECTED, (string) $tm->id, 'result_required', 'Open the match and record its result to move the draw forward.');

            return $this->formatResult($record, $clientOpId);
        }

        $newVersion = $currentVersion + 1;
        $tm->setAttribute('version', $newVersion);
        $tm->save();

        $snapshot = [
            'id' => (string) $tm->id,
            'tournament_id' => (string) $tm->tournament_id,
            'status' => $tm->status,
            'version' => $newVersion,
        ];

        $this->tracker->recordUpsert('tournament_match', $tm->id, $tournament->tenant_id ? (int) $tournament->tenant_id : null, (int) $user->id, $newVersion, $snapshot, $deviceId);
        $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_APPLIED, (string) $tm->id, resultData: $snapshot, serverVersion: $newVersion);

        return $this->formatResult($record, $clientOpId, serverData: $snapshot, serverVersion: $newVersion);
    }

    /**
     * @param  array<string, mixed>  $op
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function handleCourt(
        User $user,
        string $deviceId,
        array $op,
        ?string $entityId,
        ?int $baseVersion,
        array $payload,
    ): array {
        $clientOpId = (string) $op['id'];
        $court = Court::query()->lockForUpdate()->find((int) $entityId);

        if ($court === null) {
            $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_REJECTED, $entityId, 'not_found', 'Court not found.');

            return $this->formatResult($record, $clientOpId);
        }

        if (! $this->isTenantMember($user, $court->tenant_id)) {
            $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_REJECTED, (string) $court->id, 'unauthorized', 'Not authorized to update this court.');

            return $this->formatResult($record, $clientOpId);
        }

        $currentVersion = (int) ($court->getAttributes()['version'] ?? 1);
        if ($baseVersion !== null && $baseVersion < $currentVersion) {
            $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_CONFLICT, (string) $court->id, 'version_mismatch', 'Court configuration changed on another device.');
            $conflict = SyncConflict::query()->create([
                'user_id' => $user->id,
                'device_id' => $deviceId,
                'tenant_id' => $court->tenant_id,
                'sync_operation_id' => $record->id,
                'entity_type' => 'court',
                'entity_id' => (string) $court->id,
                'reason' => 'version_mismatch',
                'local_version' => $baseVersion,
                'server_version' => $currentVersion,
                'local_payload' => $payload,
                'server_payload' => [
                    'id' => (string) $court->id,
                    'name' => $court->name,
                    'is_active' => (bool) $court->is_active,
                    'version' => $currentVersion,
                ],
                'status' => SyncConflict::STATUS_OPEN,
            ]);

            return $this->formatResult($record, $clientOpId, conflictId: (string) $conflict->id);
        }

        $newVersion = $currentVersion + 1;
        if (isset($payload['name'])) {
            $court->name = trim((string) $payload['name']);
        }
        if (array_key_exists('is_active', $payload)) {
            $court->is_active = (bool) $payload['is_active'];
        }
        $court->setAttribute('version', $newVersion);
        $court->save();

        $snapshot = [
            'id' => (string) $court->id,
            'tenant_id' => (string) $court->tenant_id,
            'name' => $court->name,
            'is_active' => (bool) $court->is_active,
            'version' => $newVersion,
        ];

        $this->tracker->recordUpsert('court', $court->id, (int) $court->tenant_id, (int) $user->id, $newVersion, $snapshot, $deviceId);
        $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_APPLIED, (string) $court->id, resultData: $snapshot, serverVersion: $newVersion);

        return $this->formatResult($record, $clientOpId, serverData: $snapshot, serverVersion: $newVersion);
    }

    /**
     * Player profile offline updates (safe allow-listed field merge for own profile).
     *
     * @param  array<string, mixed>  $op
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function handlePlayerProfile(
        User $user,
        string $deviceId,
        array $op,
        ?int $baseVersion,
        array $payload,
    ): array {
        $clientOpId = (string) $op['id'];
        $profile = PlayerProfile::query()->lockForUpdate()->firstOrCreate(['user_id' => $user->id]);
        $currentVersion = (int) ($profile->getAttributes()['version'] ?? 1);

        if ($baseVersion !== null && $baseVersion < $currentVersion) {
            $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_CONFLICT, (string) $profile->id, 'version_mismatch', 'Profile was updated on another device.');
            $conflict = SyncConflict::query()->create([
                'user_id' => $user->id,
                'device_id' => $deviceId,
                'sync_operation_id' => $record->id,
                'entity_type' => 'player_profile',
                'entity_id' => (string) $profile->id,
                'reason' => 'version_mismatch',
                'local_version' => $baseVersion,
                'server_version' => $currentVersion,
                'local_payload' => $payload,
                'server_payload' => [
                    'id' => (string) $profile->id,
                    'in_game_name' => $profile->getAttributes()['in_game_name'] ?? null,
                    'bio' => $profile->getAttributes()['bio'] ?? null,
                    'version' => $currentVersion,
                ],
                'status' => SyncConflict::STATUS_OPEN,
            ]);

            return $this->formatResult($record, $clientOpId, conflictId: (string) $conflict->id);
        }

        $newVersion = $currentVersion + 1;
        if (array_key_exists('in_game_name', $payload)) {
            $profile->setAttribute('in_game_name', $payload['in_game_name'] !== null ? mb_substr(trim((string) $payload['in_game_name']), 0, 60) : null);
        }
        if (array_key_exists('bio', $payload)) {
            $profile->setAttribute('bio', $payload['bio'] !== null ? mb_substr(trim((string) $payload['bio']), 0, 500) : null);
        }
        $profile->setAttribute('version', $newVersion);
        $profile->save();

        $snapshot = [
            'id' => (string) $profile->id,
            'user_id' => (string) $user->id,
            'in_game_name' => $profile->getAttributes()['in_game_name'] ?? null,
            'bio' => $profile->getAttributes()['bio'] ?? null,
            'version' => $newVersion,
        ];

        $this->tracker->recordUpsert('player_profile', $profile->id, null, (int) $user->id, $newVersion, $snapshot, $deviceId);
        $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_APPLIED, (string) $profile->id, resultData: $snapshot, serverVersion: $newVersion);

        return $this->formatResult($record, $clientOpId, serverData: $snapshot, serverVersion: $newVersion);
    }

    /**
     * Never allow offline fabricated payment confirmations or subscription activations.
     *
     * @param  array<string, mixed>  $op
     * @return array<string, mixed>
     */
    private function rejectOfflinePaymentMutation(
        User $user,
        string $deviceId,
        array $op,
        string $entityType,
        ?string $entityId,
        ?string $ipAddress,
        ?string $userAgent,
    ): array {
        $clientOpId = (string) $op['id'];
        $this->logAudit($user, null, "sync.{$entityType}.rejected_offline", $entityType, is_numeric($entityId) ? (int) $entityId : null, null, [
            'device_id' => $deviceId,
            'reason' => 'payment_verification_required',
        ], $ipAddress, $userAgent);

        $record = $this->storeOperation(
            user: $user,
            deviceId: $deviceId,
            op: $op,
            status: SyncOperation::STATUS_REJECTED,
            entityId: $entityId,
            errorCode: 'payment_verification_required',
            errorMessage: 'Online verification is required for payment processing and subscription changes.',
        );

        return $this->formatResult($record, $clientOpId);
    }

    /**
     * @param  array<string, mixed>  $op
     * @return array<string, mixed>
     */
    private function rejectUnsupportedEntity(User $user, string $deviceId, array $op, string $entityType, ?string $entityId, string $clientOpId): array
    {
        $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_REJECTED, $entityId, 'unsupported_entity', "This kind of change can't be saved offline.");

        return $this->formatResult($record, $clientOpId);
    }

    private function canManageBooking(User $user, Booking $booking): bool
    {
        if ($user->hasRole('admin') || $user->hasRole('sysadmin')) {
            return true;
        }

        if ((int) $booking->user_id === (int) $user->id || (int) $booking->created_by === (int) $user->id) {
            return true;
        }

        return $this->isTenantMember($user, $booking->tenant_id);
    }

    private function canScoreMatch(User $user, GameMatch $match): bool
    {
        return (int) $match->scorer_id === (int) $user->id || MatchEngine::canManage($match, (int) $user->id);
    }

    /**
     * How many points this device already added on top of the version it knew.
     */
    private function pointsAppliedFrom(User $user, string $deviceId, GameMatch $match, int $baseVersion): int
    {
        return SyncOperation::query()
            ->where('user_id', $user->id)
            ->where('device_id', $deviceId)
            ->where('entity_type', 'match_score_event')
            ->where('entity_id', (string) $match->id)
            ->where('base_version', $baseVersion)
            ->where('status', SyncOperation::STATUS_APPLIED)
            ->count();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function updateParticipant(
        Request $request,
        OpenPlaySession $session,
        OpenPlayParticipant $participant,
        array $payload,
        bool $isManager,
        bool $isLeaving,
    ): JsonResponse {
        $controller = app(OpenPlaySessionController::class);
        $participant->setRelation('session', $session);

        if ($isLeaving || ($payload['queue_state'] ?? null) === 'checked_out') {
            return $isManager
                ? $controller->withdrawParticipant($request, $session, $participant)
                : $controller->withdraw($request, $session);
        }

        $response = response()->json(['success' => true]);
        $arrived = [ParticipantState::Registered, ParticipantState::Waitlisted];

        // Starting the session checks everyone in, so this can already be done.
        if (($payload['check_in_status'] ?? null) === 'checked_in' && in_array($participant->participant_state ?? ParticipantState::Registered, $arrived, true)) {
            $response = $controller->checkIn($request, $session, $participant);
            $participant->refresh()->setRelation('session', $session);
        }

        if ($response->getStatusCode() >= 400) {
            return $response;
        }

        $queueState = $payload['queue_state'] ?? null;

        return match (true) {
            $queueState === 'resting' && $participant->participant_state !== ParticipantState::Resting => $controller->restParticipant($request, $session, $participant),
            $queueState === 'waiting' && $participant->participant_state === ParticipantState::Resting => $controller->returnParticipant($request, $session, $participant),
            default => $response,
        };
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function updateOpenPlayMatch(
        Request $request,
        OpenPlaySession $session,
        OpenPlayMatch $match,
        array $payload,
    ): JsonResponse {
        $controller = app(OpenPlaySessionController::class);
        $status = (string) ($payload['status'] ?? '');

        if (isset($payload['winner_side']) || $status === 'completed') {
            return $controller->completeMatch($request, $session, $match);
        }

        if ($status === 'cancelled') {
            return $controller->cancelMatch($request, $session, $match);
        }

        $response = isset($payload['court_id'])
            ? $controller->assignCourt($request, $session, $match)
            : response()->json(['success' => true]);

        if ($response->getStatusCode() >= 400) {
            return $response;
        }

        $match->refresh();

        return match ($status) {
            'called' => $controller->callMatch($request, $session, $match),
            'in_progress' => $controller->startMatch($request, $session, $match),
            default => $response,
        };
    }

    private function updateSessionStatus(Request $request, OpenPlaySession $session, string $status): JsonResponse
    {
        $controller = app(OpenPlaySessionController::class);

        if ($session->status->value === $status) {
            return response()->json(['success' => true]);
        }

        $step = match ($status) {
            'published' => 'publish',
            'registration_open' => 'open_registration',
            'check_in_open' => 'open_check_in',
            'ready' => 'mark_ready',
            default => null,
        };

        if ($step !== null) {
            $request->merge(['action' => $step]);

            return $controller->lifecycle($request, $session);
        }

        return match ($status) {
            'in_progress' => $session->status === SessionStatus::Paused
                ? $controller->resume($request, $session)
                : $controller->start($request, $session),
            'paused' => $controller->pause($request, $session),
            'completed' => $controller->complete($request, $session),
            'cancelled' => $controller->cancel($request, $session),
            default => response()->json(['success' => false, 'message' => "That step isn't available offline."], 422),
        };
    }

    /**
     * Store why the online rules refused a queued change. A clash with newer
     * data becomes a conflict the user can look at; anything else is rejected.
     *
     * @param  array<string, mixed>  $op
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $serverPayload
     * @return array<string, mixed>
     */
    private function refused(
        User $user,
        string $deviceId,
        array $op,
        ?string $entityId,
        JsonResponse $response,
        ?int $tenantId,
        array $payload,
        array $serverPayload = [],
    ): array {
        $clientOpId = (string) $op['id'];
        $message = $this->online->message($response);
        $code = $response->getStatusCode();

        if ($code !== Response::HTTP_CONFLICT) {
            $reason = match ($code) {
                Response::HTTP_FORBIDDEN => 'unauthorized',
                Response::HTTP_NOT_FOUND => 'not_found',
                default => 'not_allowed',
            };
            $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_REJECTED, $entityId, $reason, $message);

            return $this->formatResult($record, $clientOpId);
        }

        $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_CONFLICT, $entityId, 'state_changed', $message);
        $conflict = SyncConflict::query()->create([
            'user_id' => $user->id,
            'device_id' => $deviceId,
            'tenant_id' => $tenantId,
            'sync_operation_id' => $record->id,
            'entity_type' => (string) $op['entity_type'],
            'entity_id' => $entityId ?? $clientOpId,
            'reason' => 'state_changed',
            'local_version' => (int) ($op['base_version'] ?? 1),
            'server_version' => (int) ($serverPayload['version'] ?? 1),
            'local_payload' => $payload,
            'server_payload' => $serverPayload,
            'status' => SyncConflict::STATUS_OPEN,
        ]);

        return $this->formatResult($record, $clientOpId, conflictId: (string) $conflict->id);
    }

    private function isTenantMember(User $user, ?int $tenantId): bool
    {
        if ($tenantId === null) {
            return false;
        }

        return TenantUser::query()
            ->where('user_id', $user->id)
            ->where('tenant_id', $tenantId)
            ->where('status', 'active')
            ->exists();
    }

    /**
     * @param  array<string, string>  $batchOutcomes
     */
    private function hasDependencyFailed(User $user, string $dependsOnOpId, array $batchOutcomes): bool
    {
        if (isset($batchOutcomes[$dependsOnOpId])) {
            return $batchOutcomes[$dependsOnOpId] !== SyncOperation::STATUS_APPLIED;
        }

        $prior = SyncOperation::query()
            ->where('user_id', $user->id)
            ->where('client_operation_id', $dependsOnOpId)
            ->latest('id')
            ->first();

        return $prior === null || $prior->status !== SyncOperation::STATUS_APPLIED;
    }

    /**
     * @param  array<string, string>  $tempIdMap
     */
    private function resolveTempId(User $user, ?string $id, array $tempIdMap): ?string
    {
        if ($id === null || $id === '') {
            return null;
        }

        if (isset($tempIdMap[$id])) {
            return $tempIdMap[$id];
        }

        if (str_starts_with($id, 'tmp_') || str_starts_with($id, 'local_')) {
            $prior = SyncOperation::query()
                ->where('user_id', $user->id)
                ->where('client_temp_id', $id)
                ->where('status', SyncOperation::STATUS_APPLIED)
                ->latest('id')
                ->first();

            if ($prior?->entity_id !== null) {
                return $prior->entity_id;
            }
        }

        return $id;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, string>  $tempIdMap
     * @return array<string, mixed>
     */
    private function resolvePayloadTempIds(User $user, array $payload, array $tempIdMap): array
    {
        foreach (['match_id', 'booking_id', 'session_id', 'tournament_id', 'participant_id'] as $key) {
            if (isset($payload[$key]) && is_string($payload[$key])) {
                $payload[$key] = $this->resolveTempId($user, $payload[$key], $tempIdMap) ?? $payload[$key];
            }
        }

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $op
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function handleOpenPlaySession(
        User $user,
        string $deviceId,
        array $op,
        string $operationType,
        ?string $entityId,
        ?string $clientTempId,
        ?int $baseVersion,
        array $payload,
    ): array {
        $clientOpId = (string) $op['id'];

        if ($operationType === 'CREATE') {
            $venueId = (int) ($payload['venue_id'] ?? $payload['tenant_id'] ?? 0);
            $venue = Tenant::query()->find($venueId);
            if ($venue === null) {
                $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_REJECTED, null, 'venue_not_found', "This venue isn't available anymore.");

                return $this->formatResult($record, $clientOpId);
            }

            $startsAt = Carbon::parse((string) ($payload['starts_at'] ?? ''));
            $endsAt = Carbon::parse((string) ($payload['ends_at'] ?? ''));
            if ($endsAt->lessThanOrEqualTo($startsAt)) {
                $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_REJECTED, null, 'invalid_schedule', 'End time must be after start time.');

                return $this->formatResult($record, $clientOpId);
            }

            $courtIds = collect(is_array($payload['court_ids'] ?? null) ? $payload['court_ids'] : [])
                ->map(fn ($id): int => (int) $id)
                ->filter(fn (int $id): bool => $id > 0)
                ->unique()
                ->values();

            if ($courtIds->isEmpty()) {
                $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_REJECTED, null, 'courts_required', 'At least one court is required.');

                return $this->formatResult($record, $clientOpId);
            }

            $courts = Court::query()->where('tenant_id', $venue->id)->whereIn('id', $courtIds)->get();
            if ($courts->count() !== $courtIds->count()) {
                $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_REJECTED, null, 'court_unavailable', 'One or more selected courts do not belong to this venue.');

                return $this->formatResult($record, $clientOpId);
            }

            $timezone = $venue->venueProfile?->timezone ?: 'Asia/Manila';

            foreach ($courts as $court) {
                $available = $this->availability->isAvailable($court, $startsAt, $endsAt, null, $timezone, null, (int) $user->id);

                if (! $available) {
                    $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_CONFLICT, $clientTempId, 'court_unavailable', "Court {$court->name} is no longer available for this schedule.");
                    $conflict = SyncConflict::query()->create([
                        'user_id' => $user->id,
                        'device_id' => $deviceId,
                        'tenant_id' => $venue->id,
                        'sync_operation_id' => $record->id,
                        'entity_type' => 'open_play_session',
                        'entity_id' => $clientTempId ?? $clientOpId,
                        'reason' => 'court_unavailable',
                        'local_version' => 1,
                        'server_version' => 1,
                        'local_payload' => $payload,
                        'server_payload' => [
                            'court_id' => (string) $court->id,
                            'court_name' => $court->name,
                            'available' => false,
                        ],
                        'status' => SyncConflict::STATUS_OPEN,
                    ]);

                    return $this->formatResult($record, $clientOpId, conflictId: (string) $conflict->id);
                }
            }

            $title = trim((string) ($payload['title'] ?? ''));
            $fee = (string) ($payload['fee'] ?? '0');
            $response = $this->online->run($user, [
                ...array_filter($payload, fn (mixed $value): bool => $value !== null && $value !== ''),
                'organizer_type' => $payload['organizer_type'] ?? 'venue',
                'organizer_id' => (int) ($payload['organizer_id'] ?? $venue->id),
                'venue_id' => $venue->id,
                'court_ids' => $courtIds->all(),
                'title' => $title !== '' ? $title : 'Open Play Session',
                'capacity' => (int) ($payload['capacity'] ?? $payload['max_participants'] ?? 12),
                'fee' => $fee,
                'member_fee' => (string) ($payload['member_fee'] ?? $fee),
                'status' => 'published',
            ], fn (Request $request): JsonResponse => app(OpenPlaySessionController::class)->store(
                $this->online->validated(StoreOpenPlaySessionRequest::class, $request),
            ));

            if ($response->getStatusCode() >= 400) {
                return $this->refused($user, $deviceId, $op, null, $response, $venue->id, $payload);
            }

            $session = OpenPlaySession::query()->findOrFail((int) $response->getData(true)['data']['id']);
            $this->tracker->recordUpsert(
                entityType: 'open_play_session',
                entityId: (string) $session->id,
                tenantId: $venue->id,
                userId: $user->id,
                version: 1,
                snapshot: $session->toArray(),
                originDeviceId: $deviceId,
            );

            $record = $this->storeOperation(
                user: $user,
                deviceId: $deviceId,
                op: $op,
                status: SyncOperation::STATUS_APPLIED,
                entityId: (string) $session->id,
                resultData: ['id' => (string) $session->id, 'slug' => $session->slug, 'status' => (string) $session->getRawOriginal('status')],
                serverVersion: 1,
            );

            return $this->formatResult($record, $clientOpId);
        }

        $session = OpenPlaySession::query()->lockForUpdate()->find((int) $entityId);
        if ($session === null) {
            $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_REJECTED, $entityId, 'not_found', 'Open play session not found.');

            return $this->formatResult($record, $clientOpId);
        }

        // Co-hosts can start and finish a session, not rename or cancel it.
        $changesSetup = isset($payload['title']) || isset($payload['description']) || in_array($payload['status'] ?? null, ['cancelled', 'canceled'], true);
        $authorized = $changesSetup
            ? Contract::setsUpOpenPlay($session, (int) $user->id)
            : Contract::canManageOpenPlay($session, (int) $user->id);

        if (! $authorized) {
            $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_REJECTED, (string) $session->id, 'unauthorized', 'Not authorized to update this session.');

            return $this->formatResult($record, $clientOpId);
        }

        $currentVersion = (int) ($session->getAttributes()['version'] ?? 1);
        if ($baseVersion !== null && $baseVersion !== $currentVersion) {
            $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_CONFLICT, (string) $session->id, 'version_conflict', 'Session was updated on another device.');

            return $this->formatResult($record, $clientOpId);
        }

        $updates = [];
        if (isset($payload['title']) && trim((string) $payload['title']) !== '') {
            $updates['title'] = trim((string) $payload['title']);
        }
        if (isset($payload['description'])) {
            $updates['description'] = (string) $payload['description'];
        }
        if (isset($payload['status'])) {
            $response = $this->online->run(
                $user,
                ['reason' => $payload['reason'] ?? 'Cancelled by the host.'],
                fn (Request $request): JsonResponse => $this->updateSessionStatus($request, $session, (string) $payload['status']),
            );

            if ($response->getStatusCode() >= 400) {
                return $this->refused($user, $deviceId, $op, (string) $session->id, $response, $session->tenant_id, $payload, [
                    'id' => (string) $session->id,
                    'status' => $session->fresh()->status->value,
                    'version' => $currentVersion,
                ]);
            }

            $session->refresh();
        }
        $updates['version'] = $currentVersion + 1;
        $session->update($updates);

        $this->tracker->recordUpsert(
            entityType: 'open_play_session',
            entityId: (string) $session->id,
            tenantId: $session->tenant_id,
            userId: $user->id,
            version: $updates['version'],
            snapshot: $session->fresh()->toArray(),
            originDeviceId: $deviceId,
        );

        $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_APPLIED, (string) $session->id, serverVersion: $updates['version']);

        return $this->formatResult($record, $clientOpId);
    }

    /**
     * @param  array<string, mixed>  $op
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function handleTournament(
        User $user,
        string $deviceId,
        array $op,
        string $operationType,
        ?string $entityId,
        ?string $clientTempId,
        ?int $baseVersion,
        array $payload,
    ): array {
        $clientOpId = (string) $op['id'];

        if ($operationType === 'CREATE') {
            $venueId = isset($payload['venue_id']) ? (int) $payload['venue_id'] : null;
            $name = trim((string) ($payload['name'] ?? ''));
            $startsAt = isset($payload['starts_at']) ? Carbon::parse((string) $payload['starts_at']) : now()->addDay();
            $hostType = (string) ($payload['host_type'] ?? 'venue');
            $courtIds = is_array($payload['court_ids'] ?? null) ? $payload['court_ids'] : [];

            // Older app versions didn't ask for courts offline. Take one that is
            // free, so the tournament still arrives.
            if ($courtIds === [] && $venueId !== null) {
                $courts = Court::query()->where('tenant_id', $venueId)->where('is_active', true)->orderBy('id')->get();
                $free = $courts->first(fn (Court $court): bool => $this->availability->isAvailable($court, $startsAt, $startsAt->copy()->addHours(8), null, 'UTC', null, (int) $user->id))
                    ?? $courts->first();
                $courtIds = $free === null ? [] : [(string) $free->id];
            }

            $response = $this->online->run($user, [
                ...array_filter($payload, fn (mixed $value): bool => $value !== null),
                'host' => [
                    'type' => $hostType,
                    'id' => (string) ($payload['host_id'] ?? ($hostType === 'venue' ? $venueId : $user->id)),
                ],
                'venue_id' => (string) $venueId,
                'court_ids' => $courtIds,
                'name' => $name !== '' ? $name : 'Tournament',
                'format' => $payload['format'] ?? 'single_elimination',
                'match_type' => $payload['match_type'] ?? 'singles',
                'game' => is_array($payload['game'] ?? null) ? $payload['game'] : ['target' => 11, 'win_by' => 2, 'best_of' => 1, 'scoring' => 'side_out'],
                'starts_at' => $startsAt->toIso8601String(),
                'registration_closes_at' => $payload['registration_closes_at'] ?? $payload['registration_deadline'] ?? $startsAt->toIso8601String(),
                'capacity' => $payload['capacity'] ?? 16,
                'entry_fee' => $payload['entry_fee'] ?? 0,
            ], fn (Request $request): JsonResponse => app(TournamentController::class)->store($request));

            if ($response->getStatusCode() >= 400) {
                return $this->refused($user, $deviceId, $op, null, $response, $venueId, $payload);
            }

            $tournament = Tournament::query()->findOrFail((int) $response->getData(true)['data']['id']);

            $this->tracker->recordUpsert(
                entityType: 'tournament',
                entityId: (string) $tournament->id,
                tenantId: $venueId,
                userId: $user->id,
                version: 1,
                snapshot: $tournament->toArray(),
                originDeviceId: $deviceId,
            );

            $record = $this->storeOperation(
                user: $user,
                deviceId: $deviceId,
                op: $op,
                status: SyncOperation::STATUS_APPLIED,
                entityId: (string) $tournament->id,
                resultData: ['id' => (string) $tournament->id, 'slug' => $tournament->slug, 'status' => $tournament->status],
                serverVersion: 1,
            );

            return $this->formatResult($record, $clientOpId);
        }

        $tournament = Tournament::query()->lockForUpdate()->find((int) $entityId);
        if ($tournament === null) {
            $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_REJECTED, $entityId, 'not_found', 'Tournament not found.');

            return $this->formatResult($record, $clientOpId);
        }

        $authorized = CompetitionView::canManage($tournament, (int) $user->id);

        if (! $authorized) {
            $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_REJECTED, (string) $tournament->id, 'unauthorized', 'Not authorized to modify this tournament.');

            return $this->formatResult($record, $clientOpId);
        }

        if (($payload['action'] ?? null) === 'start' && $tournament->status !== 'in_progress') {
            $response = $this->online->run($user, [], fn (Request $request): JsonResponse => app(TournamentController::class)->start($request, $tournament));

            if ($response->getStatusCode() >= 400) {
                return $this->refused($user, $deviceId, $op, (string) $tournament->id, $response, $tournament->tenant_id, $payload, [
                    'id' => (string) $tournament->id,
                    'status' => $tournament->status,
                ]);
            }

            $tournament->refresh();
        } else {
            $currentVersion = (int) ($tournament->getAttributes()['version'] ?? 1);
            if ($baseVersion !== null && $baseVersion !== $currentVersion) {
                $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_CONFLICT, (string) $tournament->id, 'version_conflict', 'Tournament was updated on another device.');

                return $this->formatResult($record, $clientOpId);
            }
            $tournament->update(array_filter([
                'name' => isset($payload['name']) ? trim((string) $payload['name']) : null,
                'description' => $payload['description'] ?? null,
                'version' => $currentVersion + 1,
            ], fn ($v) => $v !== null));
        }

        $newVersion = (int) ($tournament->getAttributes()['version'] ?? 1);
        $this->tracker->recordUpsert(
            entityType: 'tournament',
            entityId: (string) $tournament->id,
            tenantId: $tournament->tenant_id,
            userId: $user->id,
            version: $newVersion,
            snapshot: $tournament->toArray(),
            originDeviceId: $deviceId,
        );

        $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_APPLIED, (string) $tournament->id, serverVersion: $newVersion);

        return $this->formatResult($record, $clientOpId);
    }

    /**
     * @param  array<string, mixed>  $op
     * @param  array<string, mixed>|null  $resultData
     */
    private function storeOperation(
        User $user,
        string $deviceId,
        array $op,
        string $status,
        ?string $entityId,
        ?string $errorCode = null,
        ?string $errorMessage = null,
        ?array $resultData = null,
        ?int $serverVersion = null,
    ): SyncOperation {
        $resultPayload = [
            'id' => (string) $op['id'],
            'idempotency_key' => (string) $op['idempotency_key'],
            'entity_type' => (string) $op['entity_type'],
            'entity_id' => $entityId,
            'client_temp_id' => isset($op['client_temp_id']) ? (string) $op['client_temp_id'] : null,
            // Kept so a reviewed change can be tried again with everything that waited on it.
            'depends_on' => isset($op['depends_on_operation_id']) && $op['depends_on_operation_id'] !== '' ? (string) $op['depends_on_operation_id'] : null,
            'status' => $status,
            'server_version' => $serverVersion,
            'data' => $resultData,
            'error_code' => $errorCode,
            'error_message' => $errorMessage,
        ];

        return SyncOperation::query()->create([
            'user_id' => $user->id,
            'device_id' => $deviceId,
            'client_operation_id' => (string) $op['id'],
            'idempotency_key' => (string) $op['idempotency_key'],
            'entity_type' => (string) $op['entity_type'],
            'entity_id' => $entityId,
            'client_temp_id' => isset($op['client_temp_id']) ? (string) $op['client_temp_id'] : null,
            'operation' => strtoupper((string) $op['operation']),
            'base_version' => isset($op['base_version']) ? (int) $op['base_version'] : null,
            'payload' => is_array($op['payload'] ?? null) ? $op['payload'] : [],
            'status' => $status,
            'result_payload' => $resultPayload,
            'error_code' => $errorCode,
            'error_message' => $errorMessage,
            'applied_at' => $status === SyncOperation::STATUS_APPLIED ? now() : null,
        ]);
    }

    /**
     * @param  array<string, mixed>|null  $serverData
     * @return array<string, mixed>
     */
    /** Run-console steps a holding device may record offline, and the controller method each replays. */
    private const CONSOLE_PARTICIPANT_ACTIONS = [
        'check-in' => 'checkIn',
        'rest' => 'restParticipant',
        'return' => 'returnParticipant',
        'withdraw' => 'withdrawParticipant',
    ];

    private const CONSOLE_MATCH_ACTIONS = [
        'call' => 'callMatch',
        'start' => 'startMatch',
        'complete' => 'completeMatch',
        'cancel' => 'cancelMatch',
        'assign-court' => 'assignCourt',
    ];

    /**
     * One step the host took on the run console while offline, replayed through the same
     * controller method the online console uses, so every rule is checked again: who may
     * run the session, which players are free, which courts are open, the scoring rules.
     *
     * @param  array<string, mixed>  $op
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function handleOpenPlayConsole(User $user, string $deviceId, array $op, ?string $clientTempId, array $payload): array
    {
        $clientOpId = (string) $op['id'];
        $session = OpenPlaySession::query()->lockForUpdate()->find((int) ($payload['session_id'] ?? 0));

        if ($session === null) {
            return $this->formatResult($this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_REJECTED, null, 'not_found', 'This session was removed.'), $clientOpId);
        }

        if (! Contract::canManageOpenPlay($session, (int) $user->id)) {
            return $this->formatResult($this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_REJECTED, null, 'unauthorized', 'Only the people who run this session can change it.'), $clientOpId);
        }

        $controller = app(OpenPlaySessionController::class);
        $kind = (string) ($payload['kind'] ?? '');
        $body = is_array($payload['body'] ?? null) ? $payload['body'] : [];
        $entityId = null;

        $call = match ($kind) {
            'participant' => (function () use ($session, $payload, $controller, &$entityId): ?\Closure {
                $method = self::CONSOLE_PARTICIPANT_ACTIONS[(string) ($payload['control'] ?? '')] ?? null;
                $participant = OpenPlayParticipant::query()->where('open_play_session_id', $session->id)->find((int) ($payload['participant_id'] ?? 0));
                $entityId = $participant ? (string) $participant->id : null;

                return $method && $participant ? fn (Request $r): JsonResponse => $controller->{$method}($r, $session, $participant) : null;
            })(),
            'create_match' => (function () use ($session, $controller): \Closure {
                return fn (Request $r): JsonResponse => $controller->createManualMatch($r, $session);
            })(),
            'match' => (function () use ($session, $payload, $controller, &$entityId): ?\Closure {
                $method = self::CONSOLE_MATCH_ACTIONS[(string) ($payload['action'] ?? '')] ?? null;
                $match = OpenPlayMatch::query()->where('open_play_session_id', $session->id)->find((int) ($payload['match_id'] ?? 0));
                $entityId = $match ? (string) $match->id : null;

                return $method && $match ? fn (Request $r): JsonResponse => $controller->{$method}($r, $session, $match) : null;
            })(),
            'court_scorer' => (function () use ($session, $payload, $controller, &$entityId): ?\Closure {
                $court = $session->courts()->find((int) ($payload['court_id'] ?? 0));
                $entityId = $court ? (string) $court->id : null;

                return $court ? fn (Request $r): JsonResponse => $controller->assignCourtScorer($r, $session, $court) : null;
            })(),
            default => null,
        };

        if ($call === null) {
            return $this->formatResult($this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_REJECTED, $entityId, 'not_found', 'That player, match or court is no longer in this session.'), $clientOpId);
        }

        $response = $this->online->run($user, $body, $call);

        if ($response->getStatusCode() >= 400) {
            return $this->refused($user, $deviceId, $op, $entityId, $response, $session->tenant_id, $payload);
        }

        $data = (array) ($response->getData(true)['data'] ?? []);
        // A match made offline gets its real id here, so later steps for it find it.
        $entityId = $kind === 'create_match' ? (string) ($data['match_id'] ?? '') : $entityId;
        $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_APPLIED, $entityId, resultData: $data);

        return $this->formatResult($record, $clientOpId, serverData: $data);
    }

    /**
     * The event an operation changes the structure of (queue, players, matches, courts,
     * bracket), when it has one. Score taps and results are the court scorer's, not the hold's.
     */
    /**
     * A knockout match the holding device set up offline once both players were known.
     * The server makes that match itself when the earlier results arrive; this step only
     * gives the device's local match the server's id. It is applied only when the draw
     * here has exactly the players the device expected: if an earlier result came out
     * differently, the match and everything scored on it are held for review.
     *
     * @param  array<string, mixed>  $op
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function handleTournamentConsole(User $user, string $deviceId, array $op, array $payload): array
    {
        $clientOpId = (string) $op['id'];
        $tournament = Tournament::query()->lockForUpdate()->find((int) ($payload['tournament_id'] ?? 0));

        if ($tournament === null) {
            return $this->formatResult($this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_REJECTED, null, 'not_found', 'This tournament was removed.'), $clientOpId);
        }

        if (! CompetitionView::canManage($tournament, (int) $user->id)) {
            return $this->formatResult($this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_REJECTED, null, 'unauthorized', 'Only the people who run this tournament can set up its matches.'), $clientOpId);
        }

        $slot = ($payload['kind'] ?? null) === 'next_match'
            ? TournamentMatch::query()->where('tournament_id', $tournament->id)->lockForUpdate()->find((int) ($payload['slot_id'] ?? 0))
            : null;

        if ($slot === null) {
            return $this->formatResult($this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_REJECTED, null, 'not_found', 'That match is no longer in the draw.'), $clientOpId);
        }

        $expected = array_map(fn (mixed $id): string => (string) $id, array_values((array) ($payload['entries'] ?? [])));
        $actual = [(string) $slot->participant1_id, (string) $slot->participant2_id];

        if ($expected !== $actual) {
            $record = $this->storeOperation(
                $user,
                $deviceId,
                $op,
                SyncOperation::STATUS_CONFLICT,
                (string) $slot->id,
                'bracket_changed',
                'An earlier result in this draw came out differently on CourtFlex, so this match has other players. It and its score were kept for review.',
            );
            $conflict = SyncConflict::query()->create([
                'user_id' => $user->id,
                'device_id' => $deviceId,
                'tenant_id' => $tournament->tenant_id,
                'sync_operation_id' => $record->id,
                'entity_type' => 'tournament_console',
                'entity_id' => (string) $slot->id,
                'reason' => 'bracket_changed',
                'local_version' => 1,
                'server_version' => 1,
                'local_payload' => $payload,
                'server_payload' => ['entries' => $actual, 'match_id' => $slot->match_id === null ? null : (string) $slot->match_id],
                'status' => SyncConflict::STATUS_OPEN,
            ]);

            return $this->formatResult($record, $clientOpId, conflictId: (string) $conflict->id);
        }

        if ($slot->match_id === null) {
            TournamentDraw::ensureMatch($slot);
            $slot->refresh();
        }

        if ($slot->match_id === null) {
            return $this->formatResult($this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_FAILED, (string) $slot->id, 'match_not_ready', "This match can't start yet on CourtFlex."), $clientOpId);
        }

        $data = ['match_id' => (string) $slot->match_id, 'slot_id' => (string) $slot->id];
        $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_APPLIED, (string) $slot->match_id, resultData: $data);

        return $this->formatResult($record, $clientOpId, serverData: $data);
    }

    /**
     * Front desk work done without internet: a walk-in booking, or cash received for a
     * booking (one made earlier, or a walk-in made offline). Each is replayed through the
     * desk's own endpoint, which checks the court is still free, who may do it and what is
     * owed. Cash is the only payment method accepted from sync. A payment that can't be
     * recorded, and a walk-in whose time was taken, are kept as conflicts for the venue to
     * review, never dropped.
     *
     * @param  array<string, mixed>  $op
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function handleDesk(User $user, string $deviceId, array $op, array $payload): array
    {
        $clientOpId = (string) $op['id'];
        $club = Tenant::query()->find((int) ($payload['club_id'] ?? 0));
        $kind = (string) ($payload['kind'] ?? '');

        if ($club === null || ! in_array($kind, ['walk_in', 'cash_payment'], true)) {
            return $this->formatResult($this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_REJECTED, null, 'not_found', "This venue or desk action isn't available."), $clientOpId);
        }

        $controller = app(CompatBookingController::class);
        $body = is_array($payload['body'] ?? null) ? $payload['body'] : [];

        if ($kind === 'walk_in') {
            $response = $this->online->run($user, $body, fn (Request $r): JsonResponse => $controller->walkIn($r, $club));

            if ($response->getStatusCode() >= 400) {
                return $this->deskConflict($user, $deviceId, $op, null, $response, (int) $club->id, $payload);
            }

            $data = (array) ($response->getData(true)['data'] ?? []);
            $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_APPLIED, (string) ($data['id'] ?? ''), resultData: $data);

            return $this->formatResult($record, $clientOpId, serverData: $data);
        }

        $booking = Booking::query()->where('tenant_id', $club->id)->find((int) ($payload['booking_id'] ?? 0));

        if ($booking === null) {
            return $this->deskConflict($user, $deviceId, $op, null, $this->online->refusalResponse('This booking is no longer at the venue.', Response::HTTP_NOT_FOUND), (int) $club->id, $payload);
        }

        $cash = [
            'amount' => (string) ($body['amount'] ?? ''),
            'method' => 'cash',
            'reference_number' => $body['reference_number'] ?? null,
            'idempotency_key' => (string) ($body['idempotency_key'] ?? $op['idempotency_key']),
        ];
        $response = $this->online->run($user, $cash, fn (Request $r): JsonResponse => $controller->recordPayment($r, $club, $booking));

        if ($response->getStatusCode() >= 400) {
            return $this->deskConflict($user, $deviceId, $op, (string) $booking->id, $response, (int) $club->id, $payload);
        }

        $data = (array) ($response->getData(true)['data'] ?? []);
        $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_APPLIED, (string) $booking->id, resultData: $data);

        return $this->formatResult($record, $clientOpId, serverData: $data);
    }

    /**
     * Money taken and bookings made at the desk are never dropped: whatever the endpoint
     * refused is kept as a conflict, with its reason, for the venue to review.
     *
     * @param  array<string, mixed>  $op
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function deskConflict(User $user, string $deviceId, array $op, ?string $entityId, JsonResponse $response, int $tenantId, array $payload): array
    {
        if ($response->getStatusCode() === Response::HTTP_FORBIDDEN) {
            return $this->refused($user, $deviceId, $op, $entityId, $response, $tenantId, $payload);
        }

        $reason = ($payload['kind'] ?? '') === 'walk_in' && $response->getStatusCode() === Response::HTTP_CONFLICT
            ? 'slot_taken'
            : 'desk_refused';
        $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_CONFLICT, $entityId, $reason, $this->online->message($response));
        $conflict = SyncConflict::query()->create([
            'user_id' => $user->id,
            'device_id' => $deviceId,
            'tenant_id' => $tenantId,
            'sync_operation_id' => $record->id,
            'entity_type' => 'desk',
            'entity_id' => $entityId ?? (string) $op['id'],
            'reason' => $reason,
            'local_version' => 1,
            'server_version' => 1,
            'local_payload' => $payload,
            'server_payload' => ['message' => $this->online->message($response)],
            'status' => SyncConflict::STATUS_OPEN,
        ]);

        return $this->formatResult($record, (string) $op['id'], conflictId: (string) $conflict->id);
    }

    private function eventOf(string $entityType, string $operationType, ?string $entityId, array $payload): OpenPlaySession|Tournament|null
    {
        $id = fn (mixed $value): int => is_numeric($value) ? (int) $value : 0;

        return match ($entityType) {
            'open_play_session' => $operationType === 'CREATE' ? null : OpenPlaySession::query()->find($id($entityId)),
            'open_play_participant', 'open_play_console' => OpenPlaySession::query()->find($id($payload['session_id'] ?? null)),
            'open_play_match' => OpenPlayMatch::query()->find($id($entityId))?->session,
            'tournament' => $operationType === 'CREATE' ? null : Tournament::query()->find($id($entityId)),
            'tournament_match' => TournamentMatch::query()->find($id($entityId))?->tournament,
            'tournament_console' => Tournament::query()->find($id($payload['tournament_id'] ?? null)),
            default => null,
        };
    }

    /**
     * When someone who runs the event sends a change from a device other than the one
     * holding it offline, the change becomes a conflict for the host to review. Without a
     * live hold nothing changes, so older queued changes still apply as before.
     *
     * @param  array<string, mixed>  $op
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>|null
     */
    private function heldByAnotherDevice(
        User $user,
        string $deviceId,
        array $op,
        string $entityType,
        string $operationType,
        ?string $entityId,
        ?int $baseVersion,
        array $payload,
    ): ?array {
        // Checking a player in can't clash with the device running the session, so the
        // desk may do it from any device, as it can online.
        if ($entityType === 'open_play_console' && ($payload['kind'] ?? null) === 'participant' && ($payload['control'] ?? null) === 'check-in') {
            return null;
        }

        $event = $this->eventOf($entityType, $operationType, $entityId, $payload);

        if ($event === null || ! $this->holds->canHold($user, $event)) {
            return null;
        }

        $hold = $this->holds->heldElsewhere(OfflineHoldService::typeOf($event), (int) $event->id, $deviceId);

        if ($hold === null) {
            return null;
        }

        $who = OfflineHoldService::view($hold);
        $where = $who['device_label'] ? " ({$who['device_label']})" : '';
        $record = $this->storeOperation(
            $user,
            $deviceId,
            $op,
            SyncOperation::STATUS_CONFLICT,
            $entityId,
            'held_by_other_device',
            "{$who['user_name']} runs this event offline on another device{$where}. This change was kept for review instead of being applied.",
        );
        $conflict = SyncConflict::query()->create([
            'user_id' => $user->id,
            'device_id' => $deviceId,
            'tenant_id' => $event->tenant_id,
            'sync_operation_id' => $record->id,
            'entity_type' => $entityType,
            'entity_id' => $entityId ?? (string) $op['id'],
            'reason' => 'held_by_other_device',
            'local_version' => $baseVersion ?? 1,
            'server_version' => 1,
            'local_payload' => $payload,
            'server_payload' => ['holder' => $who, 'event_type' => OfflineHoldService::typeOf($event), 'event_id' => (string) $event->id],
            'status' => SyncConflict::STATUS_OPEN,
        ]);

        return $this->formatResult($record, (string) $op['id'], conflictId: (string) $conflict->id);
    }

    private function formatResult(
        SyncOperation $record,
        string $clientOpId,
        ?array $serverData = null,
        ?int $serverVersion = null,
        ?string $conflictId = null,
    ): array {
        return [
            'id' => $clientOpId,
            'idempotency_key' => $record->idempotency_key,
            'entity_type' => $record->entity_type,
            'entity_id' => $record->entity_id,
            'client_temp_id' => $record->client_temp_id,
            'status' => $record->status,
            'duplicate' => false,
            'server_version' => $serverVersion,
            'data' => $serverData,
            'conflict_id' => $conflictId,
            'error_code' => $record->error_code,
            'error_message' => $record->error_message,
        ];
    }

    /**
     * @param  array<string, mixed>|null  $oldValues
     * @param  array<string, mixed>|null  $newValues
     */
    private function logAudit(
        User $user,
        ?int $tenantId,
        string $action,
        string $entityType,
        ?int $entityId,
        ?array $oldValues,
        ?array $newValues,
        ?string $ipAddress,
        ?string $userAgent,
    ): void {
        AuditLog::query()->create([
            'tenant_id' => $tenantId,
            'user_id' => $user->id,
            'action' => $action,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'ip_address' => $ipAddress,
            'user_agent' => $userAgent,
        ]);
    }
}
