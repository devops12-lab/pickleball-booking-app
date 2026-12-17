<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Sync\SyncBatchRequest;
use App\Http\Requests\Sync\SyncPullRequest;
use App\Http\Requests\Sync\SyncPushRequest;
use App\Http\Requests\Sync\SyncResolveConflictRequest;
use App\Http\Requests\Sync\SyncRetryRequest;
use App\Http\Traits\ApiResponse;
use App\Models\SyncCheckpoint;
use App\Models\SyncConflict;
use App\Models\SyncOperation;
use App\Services\Sync\SyncBootstrapService;
use App\Services\Sync\SyncChangeTracker;
use App\Services\Sync\SyncConflictService;
use App\Services\Sync\SyncPullService;
use App\Services\Sync\SyncPushService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SyncController extends Controller
{
    use ApiResponse;

    public function __construct(
        private readonly SyncBootstrapService $bootstrap,
        private readonly SyncPushService $pushService,
        private readonly SyncPullService $pullService,
        private readonly SyncConflictService $conflictService,
        private readonly SyncChangeTracker $tracker,
    ) {}

    /**
     * Lightweight backend reachability, auth check, server clock, and checkpoint status.
     */
    public function status(Request $request): JsonResponse
    {
        $user = $request->user();
        $deviceId = trim((string) $request->query('device_id', ''));

        $checkpoint = $deviceId !== ''
            ? SyncCheckpoint::query()->where('user_id', $user->id)->where('device_id', $deviceId)->first()
            : null;

        $openConflicts = SyncConflict::query()
            ->where('user_id', $user->id)
            ->where('status', SyncConflict::STATUS_OPEN)
            ->count();

        return $this->successResponse([
            'available' => true,
            'server_time' => now()->toIso8601String(),
            'api_version' => (string) config('sync.api_version', '1.0'),
            'min_client_version' => (string) config('sync.min_client_version', '1.0.0'),
            'latest_sequence' => $this->tracker->latestSequence(),
            'permission_version' => (int) ($user->getAttributes()['version'] ?? 1),
            'open_conflicts' => $openConflicts,
            'user' => [
                'id' => (string) $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'account_status' => $user->account_status,
            ],
            'checkpoint' => $checkpoint !== null ? [
                'device_id' => $checkpoint->device_id,
                'last_sequence' => (int) $checkpoint->last_sequence,
                'permission_version' => (int) $checkpoint->permission_version,
                'last_synced_at' => $checkpoint->last_synced_at?->toIso8601String(),
            ] : null,
        ], 'Synchronization service is available.');
    }

    /**
     * Role- and permission-scoped initial offline dataset.
     */
    public function bootstrap(Request $request): JsonResponse
    {
        $deviceId = trim((string) $request->query('device_id', ''));
        if ($deviceId === '') {
            return $this->errorResponse('A device_id query parameter is required.', ['device_id' => ['The device_id field is required.']], 422);
        }

        $data = $this->bootstrap->build(
            user: $request->user(),
            deviceId: mb_substr($deviceId, 0, 64),
            platform: $request->query('platform') ? mb_substr((string) $request->query('platform'), 0, 40) : null,
            appVersion: $request->query('app_version') ? mb_substr((string) $request->query('app_version'), 0, 40) : null,
        );

        return $this->successResponse($data, 'Offline bootstrap dataset loaded.');
    }

    /**
     * Push queued offline operations with idempotency and partial-batch semantics.
     */
    public function push(SyncPushRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $result = $this->pushService->push(
            user: $request->user(),
            deviceId: (string) $validated['device_id'],
            operations: $validated['operations'],
            ipAddress: $request->ip(),
            userAgent: $request->userAgent(),
        );

        return $this->successResponse($result, 'Synchronization push processed.');
    }

    /**
     * Pull incremental changes since the device cursor.
     */
    public function pull(SyncPullRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $result = $this->pullService->pull(
            user: $request->user(),
            deviceId: (string) $validated['device_id'],
            cursor: (int) $validated['cursor'],
            limit: (int) ($validated['limit'] ?? config('sync.default_pull_limit', 100)),
            ackCursor: isset($validated['ack_cursor']) ? (int) $validated['ack_cursor'] : null,
        );

        return $this->successResponse($result, 'Incremental changes retrieved.');
    }

    /**
     * Combined push + pull round trip for mobile efficiency.
     */
    public function batch(SyncBatchRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $operations = $validated['operations'] ?? [];

        $pushResult = $operations !== []
            ? $this->pushService->push(
                user: $request->user(),
                deviceId: (string) $validated['device_id'],
                operations: $operations,
                ipAddress: $request->ip(),
                userAgent: $request->userAgent(),
            )
            : null;

        $pullResult = $this->pullService->pull(
            user: $request->user(),
            deviceId: (string) $validated['device_id'],
            cursor: (int) $validated['cursor'],
            limit: (int) ($validated['limit'] ?? config('sync.default_pull_limit', 100)),
            ackCursor: isset($validated['ack_cursor']) ? (int) $validated['ack_cursor'] : null,
        );

        return $this->successResponse([
            'push' => $pushResult,
            'pull' => $pullResult,
        ], 'Batch synchronization completed.');
    }

    /**
     * List unresolved (or filtered) sync conflicts for the current user/venue.
     */
    public function conflicts(Request $request): JsonResponse
    {
        $status = (string) $request->query('status', SyncConflict::STATUS_OPEN);
        $conflicts = $this->conflictService->listForUser($request->user(), $status);

        return $this->successResponse([
            'conflicts' => $conflicts->map(fn (SyncConflict $c): array => [
                'id' => (string) $c->id,
                'entity_type' => $c->entity_type,
                'entity_id' => $c->entity_id,
                'reason' => $c->reason,
                'local_version' => $c->local_version,
                'server_version' => $c->server_version,
                'local_payload' => $c->local_payload,
                'server_payload' => $c->server_payload,
                'status' => $c->status,
                'resolved_at' => $c->resolved_at?->toIso8601String(),
                'resolution_notes' => $c->resolution_notes,
                'created_at' => $c->created_at?->toIso8601String(),
            ])->values()->all(),
        ], 'Conflicts retrieved.');
    }

    /**
     * Resolve an open conflict.
     */
    public function resolveConflict(SyncResolveConflictRequest $request, SyncConflict $conflict): JsonResponse
    {
        $validated = $request->validated();

        $resolved = $this->conflictService->resolve(
            user: $request->user(),
            conflict: $conflict,
            resolution: (string) $validated['resolution'],
            notes: $validated['notes'] ?? null,
            mergedPayload: $validated['merged_payload'] ?? null,
        );

        return $this->successResponse([
            'id' => (string) $resolved->id,
            'status' => $resolved->status,
            'resolved_at' => $resolved->resolved_at?->toIso8601String(),
            'resolution_notes' => $resolved->resolution_notes,
        ], 'Conflict resolved.');
    }

    /**
     * Recent synchronization history for the authenticated user.
     */
    public function history(Request $request): JsonResponse
    {
        $deviceId = trim((string) $request->query('device_id', ''));

        $operations = SyncOperation::query()
            ->where('user_id', $request->user()->id)
            ->when($deviceId !== '', fn ($q) => $q->where('device_id', $deviceId))
            ->orderByDesc('created_at')
            ->limit(100)
            ->get();

        return $this->successResponse([
            'operations' => $operations->map(fn (SyncOperation $op): array => [
                'id' => (string) $op->id,
                'client_operation_id' => $op->client_operation_id,
                'idempotency_key' => $op->idempotency_key,
                'device_id' => $op->device_id,
                'entity_type' => $op->entity_type,
                'entity_id' => $op->entity_id,
                'operation' => $op->operation,
                'status' => $op->status,
                'error_code' => $op->error_code,
                'error_message' => $op->error_message,
                'applied_at' => $op->applied_at?->toIso8601String(),
                'created_at' => $op->created_at?->toIso8601String(),
            ])->values()->all(),
        ], 'Synchronization history retrieved.');
    }

    /**
     * Retry previously failed operations owned by the current user.
     */
    public function retry(SyncRetryRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $user = $request->user();

        $failedOps = SyncOperation::query()
            ->where('user_id', $user->id)
            ->whereIn('id', $validated['operation_ids'])
            ->where('status', SyncOperation::STATUS_FAILED)
            ->orderBy('id')
            ->get();

        if ($failedOps->isEmpty()) {
            return $this->successResponse(['results' => []], 'No eligible failed operations to retry.');
        }

        // Convert each failed op into a fresh idempotent retry attempt
        $retryBatch = $failedOps->map(fn (SyncOperation $op): array => [
            'id' => $op->client_operation_id,
            'idempotency_key' => "{$op->idempotency_key}:retry:".now()->timestamp,
            'entity_type' => $op->entity_type,
            'entity_id' => $op->entity_id,
            'client_temp_id' => $op->client_temp_id,
            'operation' => $op->operation,
            'base_version' => $op->base_version,
            'payload' => $op->payload ?? [],
        ])->values()->all();

        $result = $this->pushService->push(
            user: $user,
            deviceId: (string) $validated['device_id'],
            operations: $retryBatch,
            ipAddress: $request->ip(),
            userAgent: $request->userAgent(),
        );

        return $this->successResponse($result, 'Retry batch processed.');
    }
}
