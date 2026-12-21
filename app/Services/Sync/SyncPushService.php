<?php

namespace App\Services\Sync;

use App\Enums\MatchLifecycleStatus;
use App\Enums\SessionStatus;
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
use App\Support\Compat\CommunityView;
use App\Support\Compat\MatchEngine;
use App\Support\Compat\TournamentDraw;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

class SyncPushService
{
    public function __construct(
        private readonly BookingAvailabilityService $availability,
        private readonly SyncChangeTracker $tracker,
    ) {}

    /**
     * Process a batch of offline queued operations with per-operation transactions,
     * idempotency checks, dependency resolution, and conflict detection.
     *
     * @param  list<array<string, mixed>>  $operations
     * @return array<string, mixed>
     */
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
                    errorMessage: 'Parent operation did not succeed; dependent operation was skipped.',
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
                return match ($entityType) {
                    'booking' => $this->handleBooking($user, $deviceId, $op, $operationType, $entityId, $clientTempId, $baseVersion, $payload, $ipAddress, $userAgent),
                    'match' => $this->handleMatch($user, $deviceId, $op, $operationType, $entityId, $clientTempId, $payload),
                    'match_score_event' => $this->handleMatchScoreEvent($user, $deviceId, $op, $entityId, $baseVersion, $payload),
                    'match_result' => $this->handleMatchResult($user, $deviceId, $op, $entityId, $baseVersion, $payload),
                    'open_play_session' => $this->handleOpenPlaySession($user, $deviceId, $op, $operationType, $entityId, $clientTempId, $baseVersion, $payload),
                    'open_play_participant' => $this->handleOpenPlayParticipant($user, $deviceId, $op, $operationType, $entityId, $baseVersion, $payload),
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
            $record = $this->storeOperation(
                user: $user,
                deviceId: $deviceId,
                op: $op,
                status: SyncOperation::STATUS_FAILED,
                entityId: $entityId,
                errorCode: 'server_error',
                errorMessage: $e->getMessage(),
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

            if ($court === null || ! $court->is_active) {
                $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_REJECTED, null, 'court_unavailable', 'Court does not exist or is inactive.');

                return $this->formatResult($record, $clientOpId);
            }

            if (isset($payload['tenant_id']) && (int) $payload['tenant_id'] !== (int) $court->tenant_id) {
                $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_REJECTED, null, 'unauthorized_club', 'Court does not belong to the specified club.');

                return $this->formatResult($record, $clientOpId);
            }

            $startsAt = Carbon::parse((string) ($payload['starts_at'] ?? ''));
            $endsAt = Carbon::parse((string) ($payload['ends_at'] ?? ''));
            $timezone = $court->tenant?->getAttributes()['timezone'] ?? 'Asia/Manila';

            // Lock existing bookings on this court inside the transaction to prevent double-booking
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
            $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_CONFLICT, $entityId, 'record_deleted', 'Booking no longer exists on the server.');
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
            $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_REJECTED, (string) $booking->id, 'unauthorized', 'You do not have permission to modify this booking.');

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
            $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_REJECTED, $entityId, 'unsupported_operation', 'Only match creation is supported on the match entity.');

            return $this->formatResult($record, $clientOpId);
        }

        $match = MatchEngine::create($payload, $user);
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

        // Preserve concurrent score history via conflict instead of blind last-write-wins
        if ($existingEvent === null && $baseVersion !== null && $baseVersion < $currentVersion) {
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
                'server_version' => $currentVersion,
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

        if ($match->status === 'scheduled') {
            $match->status = 'in_progress';
            $match->started_at = $match->started_at ?? now();
            $match->save();
        }

        $type = (string) ($payload['type'] ?? 'rally');
        $winner = isset($payload['winner']) ? (int) $payload['winner'] : null;

        MatchEngine::recordEvent($match, $eventUuid, $type, $winner, (int) $user->id);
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
        if ($baseVersion !== null && $baseVersion < $currentVersion) {
            $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_CONFLICT, (string) $match->id, 'version_mismatch', 'Match state changed on the server before result submission.');
            $conflict = SyncConflict::query()->create([
                'user_id' => $user->id,
                'device_id' => $deviceId,
                'tenant_id' => $match->venue_id,
                'sync_operation_id' => $record->id,
                'entity_type' => 'match_result',
                'entity_id' => (string) $match->id,
                'reason' => 'version_mismatch',
                'local_version' => $baseVersion,
                'server_version' => $currentVersion,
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

        if (method_exists(MatchEngine::class, 'submitResult')) {
            MatchEngine::submitResult($match, $user);
        } else {
            $match->status = 'awaiting_confirmation';
            $match->save();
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
            $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_REJECTED, $entityId, 'not_found', 'Open Play session not found.');

            return $this->formatResult($record, $clientOpId);
        }

        if ($operationType === 'CREATE') {
            $targetUserId = (int) ($payload['user_id'] ?? $user->id);
            if ($targetUserId !== (int) $user->id && ! $this->isTenantMember($user, $session->tenant_id)) {
                $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_REJECTED, null, 'unauthorized', 'Not authorized to register another participant.');

                return $this->formatResult($record, $clientOpId);
            }

            $existing = OpenPlayParticipant::query()
                ->where('open_play_session_id', $session->id)
                ->where('user_id', $targetUserId)
                ->first();

            if ($existing !== null) {
                $snapshot = [
                    'id' => (string) $existing->id,
                    'session_id' => (string) $session->id,
                    'user_id' => (string) $targetUserId,
                    'status' => $existing->status,
                    'check_in_status' => $existing->check_in_status,
                    'version' => (int) ($existing->getAttributes()['version'] ?? 1),
                ];
                $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_APPLIED, (string) $existing->id, resultData: $snapshot, serverVersion: $snapshot['version']);

                return $this->formatResult($record, $clientOpId, serverData: $snapshot, serverVersion: $snapshot['version']);
            }

            $activeCount = OpenPlayParticipant::query()
                ->where('open_play_session_id', $session->id)
                ->where('status', 'registered')
                ->count();

            $isWaitlisted = $session->max_participants > 0 && $activeCount >= $session->max_participants;
            $waitlistPosition = $isWaitlisted
                ? ((int) OpenPlayParticipant::query()->where('open_play_session_id', $session->id)->max('waitlist_position')) + 1
                : null;

            $participant = OpenPlayParticipant::query()->create([
                'open_play_session_id' => $session->id,
                'user_id' => $targetUserId,
                'status' => $isWaitlisted ? 'waitlisted' : 'registered',
                'check_in_status' => 'pending',
                'waitlist_position' => $waitlistPosition,
            ]);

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

        $participant = OpenPlayParticipant::query()->lockForUpdate()->find((int) $entityId);
        if ($participant === null) {
            $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_REJECTED, $entityId, 'not_found', 'Participant record not found.');

            return $this->formatResult($record, $clientOpId);
        }

        if ((int) $participant->user_id !== (int) $user->id
            && (int) $session->host_id !== (int) $user->id
            && ! $this->isTenantMember($user, $session->tenant_id)
            && ! $user->hasRole('admin')
            && ! $user->hasRole('sysadmin')) {
            $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_REJECTED, (string) $participant->id, 'unauthorized', 'Not authorized to update this participant.');

            return $this->formatResult($record, $clientOpId);
        }

        $currentVersion = (int) ($participant->getAttributes()['version'] ?? 1);
        if ($baseVersion !== null && $baseVersion < $currentVersion) {
            $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_CONFLICT, (string) $participant->id, 'version_mismatch', 'Participant status changed on another device.');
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

        $newVersion = $currentVersion + 1;
        if ($operationType === 'DELETE') {
            $participant->status = 'withdrawn';
        } else {
            if (isset($payload['check_in_status'])) {
                $participant->check_in_status = (string) $payload['check_in_status'];
            }
            if (isset($payload['queue_state']) && in_array((string) $payload['queue_state'], ['waiting', 'resting', 'playing', 'checked_out'], true)) {
                $participant->queue_state = (string) $payload['queue_state'];
            }
            if (isset($payload['status']) && in_array((string) $payload['status'], ['registered', 'waitlisted', 'withdrawn'], true)) {
                $participant->status = (string) $payload['status'];
            }
        }
        $participant->setAttribute('version', $newVersion);
        $participant->save();

        $snapshot = [
            'id' => (string) $participant->id,
            'session_id' => (string) $session->id,
            'user_id' => (string) $participant->user_id,
            'status' => $participant->status,
            'check_in_status' => $participant->check_in_status,
            'queue_state' => $participant->queue_state,
            'version' => $newVersion,
        ];

        $this->tracker->recordUpsert('open_play_participant', $participant->id, $session->tenant_id ? (int) $session->tenant_id : null, (int) $participant->user_id, $newVersion, $snapshot, $deviceId);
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
            $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_REJECTED, $entityId, 'not_found', 'Open Play match not found.');

            return $this->formatResult($record, $clientOpId);
        }

        $session = $match->session;
        $authorized = $user->hasRole('admin')
            || $user->hasRole('sysadmin')
            || (int) $session->host_id === (int) $user->id
            || $this->isTenantMember($user, $session->tenant_id);

        if (! $authorized) {
            $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_REJECTED, (string) $match->id, 'unauthorized', 'Not authorized to update Open Play match results.');

            return $this->formatResult($record, $clientOpId);
        }

        $currentVersion = (int) ($match->getAttributes()['version'] ?? 1);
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

        $newVersion = $currentVersion + 1;
        if (isset($payload['court_id']) && is_numeric($payload['court_id'])) {
            $match->court_id = (int) $payload['court_id'];
        }
        if (isset($payload['status']) && MatchLifecycleStatus::tryFrom((string) $payload['status']) !== null) {
            $match->status = (string) $payload['status'];
            if ($match->status === MatchLifecycleStatus::InProgress && $match->started_at === null) {
                $match->started_at = now();
            }
            if ($match->status === MatchLifecycleStatus::Completed && $match->ended_at === null) {
                $match->ended_at = now();
            }
        }
        if (isset($payload['score'])) {
            $match->score = trim((string) $payload['score']);
        }
        if (isset($payload['winner_side']) && in_array((int) $payload['winner_side'], [0, 1], true)) {
            $match->winner_side = (int) $payload['winner_side'];
            $match->status = 'completed';
            $match->ended_at = now();
        }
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
            $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_REJECTED, $entityId, 'not_found', 'Tournament match not found.');

            return $this->formatResult($record, $clientOpId);
        }

        $tournament = $tm->tournament;
        $authorized = $user->hasRole('admin')
            || $user->hasRole('sysadmin')
            || (int) $tournament->created_by === (int) $user->id
            || $this->isTenantMember($user, $tournament->tenant_id);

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

        $newVersion = $currentVersion + 1;
        if (isset($payload['status']) && in_array($payload['status'], ['scheduled', 'in_progress', 'completed'], true)) {
            $tm->status = (string) $payload['status'];
        }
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
        $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_REJECTED, $entityId, 'unsupported_entity', "Unsupported sync entity type: {$entityType}.");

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
        if ($user->hasRole('admin') || $user->hasRole('sysadmin')) {
            return true;
        }

        if ((int) $match->scorer_id === (int) $user->id || (int) $match->created_by === (int) $user->id) {
            return true;
        }

        if ($match->players->contains('user_id', $user->id)) {
            return true;
        }

        return $this->isTenantMember($user, $match->venue_id);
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
                $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_REJECTED, null, 'venue_not_found', 'Venue does not exist.');

                return $this->formatResult($record, $clientOpId);
            }

            $isOperator = $this->isTenantMember($user, $venue->id) || $user->hasRole('organizer') || $user->hasRole('admin') || $user->hasRole('sysadmin');
            if (! $isOperator) {
                $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_REJECTED, null, 'unauthorized', 'You do not have permission to host sessions at this venue.');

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

            $timezone = $venue->getAttributes()['timezone'] ?? 'Asia/Manila';

            foreach ($courts as $court) {
                $overlappingBooking = Booking::query()
                    ->where('court_id', $court->id)
                    ->whereIn('status', ['pending', 'confirmed'])
                    ->where('starts_at', '<', $endsAt->copy()->utc())
                    ->where('ends_at', '>', $startsAt->copy()->utc())
                    ->lockForUpdate()
                    ->first();

                $overlappingSession = OpenPlaySession::query()
                    ->whereIn('status', CommunityView::ACTIVE_SESSION_STATUSES)
                    ->where('starts_at', '<', $endsAt->copy()->utc())
                    ->where('ends_at', '>', $startsAt->copy()->utc())
                    ->whereHas('courts', fn ($q) => $q->where('courts.id', $court->id))
                    ->lockForUpdate()
                    ->first();

                $available = $overlappingBooking === null
                    && $overlappingSession === null
                    && $this->availability->isAvailable($court, $startsAt, $endsAt, null, $timezone);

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

            $title = trim((string) ($payload['title'] ?? 'Open Play Session'));
            $session = OpenPlaySession::query()->create([
                'tenant_id' => $venue->id,
                'organizer_type' => (string) ($payload['organizer_type'] ?? 'venue'),
                'organizer_id' => isset($payload['organizer_id']) ? (int) $payload['organizer_id'] : $venue->id,
                'host_id' => $user->id,
                'court_id' => $courts->first()->id,
                'title' => $title !== '' ? $title : 'Open Play Session',
                'description' => (string) ($payload['description'] ?? ''),
                'session_type' => (string) ($payload['session_type'] ?? 'open_play'),
                'skill_level' => (string) ($payload['skill_level'] ?? 'all'),
                'play_mode' => (string) ($payload['play_mode'] ?? 'doubles'),
                'team_mode' => (string) ($payload['team_mode'] ?? 'ad_hoc'),
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'registration_deadline' => isset($payload['registration_deadline']) ? Carbon::parse((string) $payload['registration_deadline']) : $startsAt,
                'max_participants' => max(4, min(200, (int) ($payload['capacity'] ?? $payload['max_participants'] ?? 12))),
                'fee' => number_format(max(0, (float) ($payload['fee'] ?? 0)), 2, '.', ''),
                'member_fee' => number_format(max(0, (float) ($payload['member_fee'] ?? $payload['fee'] ?? 0)), 2, '.', ''),
                'members_only' => (bool) ($payload['members_only'] ?? false),
                'status' => 'published',
                'slug' => Str::slug($title !== '' ? $title : 'open-play').'-'.Str::lower(Str::random(6)),
                'version' => 1,
            ]);

            $session->courts()->sync($courtIds->all());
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
                resultData: ['id' => (string) $session->id, 'slug' => $session->slug, 'status' => 'published'],
                serverVersion: 1,
            );

            return $this->formatResult($record, $clientOpId);
        }

        $session = OpenPlaySession::query()->lockForUpdate()->find((int) $entityId);
        if ($session === null) {
            $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_REJECTED, $entityId, 'not_found', 'Open play session not found.');

            return $this->formatResult($record, $clientOpId);
        }

        $authorized = (int) $session->host_id === (int) $user->id
            || ($session->tenant_id !== null && $this->isTenantMember($user, (int) $session->tenant_id))
            || $user->hasRole('admin')
            || $user->hasRole('sysadmin');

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
            $status = SessionStatus::tryFrom((string) $payload['status']);
            if ($status !== null) {
                $updates['status'] = $status->value;
            }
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
            $authorized = $user->hasRole('organizer')
                || $user->hasRole('admin')
                || $user->hasRole('sysadmin')
                || ($venueId !== null && $this->isTenantMember($user, $venueId));

            if (! $authorized) {
                $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_REJECTED, null, 'unauthorized', 'Not authorized to create tournaments.');

                return $this->formatResult($record, $clientOpId);
            }

            $name = trim((string) ($payload['name'] ?? 'Tournament'));
            $startsAt = isset($payload['starts_at']) ? Carbon::parse((string) $payload['starts_at']) : now()->addDay();
            $endsAt = isset($payload['ends_at']) ? Carbon::parse((string) $payload['ends_at']) : $startsAt->copy()->addHours(8);
            $deadline = isset($payload['registration_deadline']) ? Carbon::parse((string) $payload['registration_deadline']) : $startsAt->copy();
            $tournament = Tournament::query()->create([
                'tenant_id' => $venueId,
                'venue_id' => $venueId,
                'organizer_id' => $user->id,
                'host_type' => (string) ($payload['host_type'] ?? 'venue'),
                'host_id' => isset($payload['host_id']) ? (int) $payload['host_id'] : $venueId,
                'name' => $name !== '' ? $name : 'Tournament',
                'slug' => Str::slug($name !== '' ? $name : 'tournament').'-'.Str::lower(Str::random(6)),
                'description' => (string) ($payload['description'] ?? ''),
                'format' => (string) ($payload['format'] ?? 'single_elimination'),
                'match_type' => (string) ($payload['match_type'] ?? 'singles'),
                'court_ids' => is_array($payload['court_ids'] ?? null) ? $payload['court_ids'] : [],
                'game' => is_array($payload['game'] ?? null) ? $payload['game'] : ['target' => 11, 'win_by' => 2, 'best_of' => 1, 'scoring' => 'side_out'],
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'registration_deadline' => $deadline,
                'entry_fee' => number_format(max(0, (float) ($payload['entry_fee'] ?? 0)), 2, '.', ''),
                'capacity' => max(4, min(256, (int) ($payload['capacity'] ?? 16))),
                'max_teams' => max(4, min(256, (int) ($payload['capacity'] ?? 16))),
                'status' => 'registration',
                'version' => 1,
            ]);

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

        $authorized = (int) $tournament->organizer_id === (int) $user->id
            || ($tournament->tenant_id !== null && $this->isTenantMember($user, (int) $tournament->tenant_id))
            || $user->hasRole('admin')
            || $user->hasRole('sysadmin');

        if (! $authorized) {
            $record = $this->storeOperation($user, $deviceId, $op, SyncOperation::STATUS_REJECTED, (string) $tournament->id, 'unauthorized', 'Not authorized to modify this tournament.');

            return $this->formatResult($record, $clientOpId);
        }

        if (($payload['action'] ?? null) === 'start' && $tournament->status !== 'in_progress') {
            TournamentDraw::generate($tournament);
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
