<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Sync\SyncBatchRequest;
use App\Http\Requests\Sync\SyncPullRequest;
use App\Http\Requests\Sync\SyncPushRequest;
use App\Http\Requests\Sync\SyncResolveConflictRequest;
use App\Http\Requests\Sync\SyncRetryRequest;
use App\Http\Requests\Sync\SyncUploadRequest;
use App\Http\Traits\ApiResponse;
use App\Models\OpenPlaySession;
use App\Models\SyncCheckpoint;
use App\Models\SyncConflict;
use App\Models\SyncDevice;
use App\Models\SyncOperation;
use App\Models\SyncUpload;
use App\Models\Tournament;
use App\Services\Sync\SyncBootstrapService;
use App\Services\Sync\SyncChangeTracker;
use App\Services\Sync\SyncConflictService;
use App\Services\Sync\SyncPullService;
use App\Services\Sync\SyncPushService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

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

        // The device says how much it holds unsent, so the sync health screen can show it.
        if ($deviceId !== '' && mb_strlen($deviceId) <= 64 && $request->has('pending')) {
            $count = fn (string $key): int => max(0, min(100000, (int) $request->query($key, 0)));
            SyncDevice::query()->updateOrCreate(
                ['user_id' => $user->id, 'device_id' => $deviceId],
                [
                    'last_seen_at' => now(),
                    'pending_count' => $count('pending'),
                    'failed_count' => $count('failed'),
                    'conflict_count' => $count('conflicts'),
                    'queue_reported_at' => now(),
                ],
            );
        }

        // Every open conflict this person can review: their own, their venues' and their events'.
        $openConflicts = $this->conflictService->listForUser($user, SyncConflict::STATUS_OPEN)->count();

        return $this->successResponse([
            'available' => true,
            'server_time' => now()->toIso8601String(),
            'api_version' => (string) config('sync.api_version', '1.0'),
            'min_client_version' => (string) config('sync.min_client_version', '1.0.0'),
            'offline_session_ttl_hours' => (int) config('sync.offline_session_ttl_hours', 72),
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

        // "Prepare for offline use": one session or tournament downloaded in full.
        $prepare = null;
        $prepareType = (string) $request->query('prepare_type', '');

        if ($prepareType !== '') {
            $prepareId = (string) $request->query('prepare_id', '');
            $prepare = match ($prepareType) {
                'open_play' => ctype_digit($prepareId) ? OpenPlaySession::query()->find($prepareId) : null,
                'tournament' => ctype_digit($prepareId) ? Tournament::query()->find($prepareId) : null,
                default => false,
            };

            if ($prepare === false) {
                return $this->errorResponse('Choose an open play session or a tournament to prepare.', ['prepare_type' => ['Use open_play or tournament.']], 422);
            }

            if ($prepare === null) {
                return $this->errorResponse("We couldn't find that event. It may have been removed.", code: 404);
            }

            if (! $this->bootstrap->canPrepare($request->user(), $prepare)) {
                return $this->errorResponse('You can prepare an event for offline use when you run it, work at its venue, play in it or umpire it.', code: 403);
            }
        }

        $data = $this->bootstrap->build(
            user: $request->user(),
            deviceId: mb_substr($deviceId, 0, 64),
            platform: $request->query('platform') ? mb_substr((string) $request->query('platform'), 0, 40) : null,
            appVersion: $request->query('app_version') ? mb_substr((string) $request->query('app_version'), 0, 40) : null,
            prepare: $prepare,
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
            'conflicts' => $conflicts->map(fn (SyncConflict $c): array => $this->conflictService->view($c))->values()->all(),
        ], 'Conflicts retrieved.');
    }

    /**
     * Resolve an open conflict.
     */
    public function resolveConflict(SyncResolveConflictRequest $request, SyncConflict $conflict): JsonResponse
    {
        $validated = $request->validated();

        $outcome = $this->conflictService->settle(
            user: $request->user(),
            conflict: $conflict,
            resolution: (string) $validated['resolution'],
            notes: $validated['notes'] ?? null,
            mergedPayload: $validated['merged_payload'] ?? null,
        );
        $resolved = $outcome['conflict']->load(['user:id,name', 'syncOperation', 'resolver:id,name']);

        return $this->successResponse([
            ...$this->conflictService->view($resolved),
            // The change and the ones that waited on it, when it was tried again.
            'retried' => $outcome['retried'],
        ], $outcome['retried'] === [] ? 'Conflict resolved.' : 'Tried again and saved.');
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

    /**
     * Explicitly register or heartbeat an offline-capable device.
     */
    public function registerDevice(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'device_id' => ['required', 'string', 'max:64'],
            'device_name' => ['nullable', 'string', 'max:120'],
            'platform' => ['nullable', 'string', 'max:40'],
            'app_version' => ['nullable', 'string', 'max:40'],
        ]);

        $device = SyncDevice::query()->updateOrCreate(
            ['user_id' => $request->user()->id, 'device_id' => $validated['device_id']],
            [
                'device_name' => $validated['device_name'] ?? null,
                'platform' => $validated['platform'] ?? null,
                'app_version' => $validated['app_version'] ?? null,
                'last_seen_at' => now(),
            ],
        );

        if ($device->isRevoked()) {
            return $this->errorResponse('This device has been revoked from offline synchronization.', [], 403);
        }

        return $this->successResponse([
            'device_id' => $device->device_id,
            'platform' => $device->platform,
            'app_version' => $device->app_version,
            'last_seen_at' => $device->last_seen_at?->toIso8601String(),
        ], 'Device registered for offline synchronization.');
    }

    /**
     * Idempotent server-validated offline attachment upload endpoint.
     */
    public function upload(SyncUploadRequest $request): JsonResponse
    {
        $startedAt = microtime(true);
        $correlationId = (string) ($request->header('X-Correlation-Id') ?: Str::uuid());
        $validated = $request->validated();
        $user = $request->user();

        $device = SyncDevice::query()->updateOrCreate(
            ['user_id' => $user->id, 'device_id' => (string) $validated['device_id']],
            ['last_seen_at' => now()],
        );

        if ($device->isRevoked()) {
            return $this->errorResponse('This device has been revoked from offline synchronization.', [], 403);
        }

        $existing = SyncUpload::query()
            ->where('idempotency_key', (string) $validated['idempotency_key'])
            ->first();

        if ($existing !== null) {
            if ((int) $existing->user_id !== (int) $user->id) {
                return $this->errorResponse('Upload idempotency key belongs to another account.', [], 409);
            }

            return $this->successResponse([
                'id' => (string) $existing->id,
                'client_upload_id' => $existing->client_upload_id,
                'entity_type' => $existing->entity_type,
                'entity_id' => $existing->entity_id,
                'storage_path' => $existing->storage_path,
                'status' => $existing->status,
                'duplicate' => true,
            ], 'Attachment already uploaded.');
        }

        $file = $request->file('file');
        $disk = (string) config('sync.uploads.disk', 'public');
        $directory = "sync-uploads/{$user->id}/{$validated['entity_type']}";
        $storedPath = $file->store($directory, $disk);
        $sha256 = is_string($file->getRealPath()) ? hash_file('sha256', $file->getRealPath()) : null;

        $upload = SyncUpload::query()->create([
            'user_id' => $user->id,
            'device_id' => (string) $validated['device_id'],
            'client_upload_id' => (string) $validated['client_upload_id'],
            'idempotency_key' => (string) $validated['idempotency_key'],
            'entity_type' => (string) $validated['entity_type'],
            'entity_id' => $validated['entity_id'] ?? null,
            'original_name' => mb_substr($file->getClientOriginalName(), 0, 255),
            'mime_type' => (string) ($file->getMimeType() ?? 'application/octet-stream'),
            'size_bytes' => (int) $file->getSize(),
            'sha256' => $sha256 ?: null,
            'disk' => $disk,
            'storage_path' => $storedPath ?: null,
            'status' => SyncUpload::STATUS_STORED,
            'uploaded_at' => now(),
        ]);

        Log::info('sync.upload.stored', [
            'correlation_id' => $correlationId,
            'user_id' => $user->id,
            'device_id' => $validated['device_id'],
            'entity_type' => $validated['entity_type'],
            'size_bytes' => $upload->size_bytes,
            'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
        ]);

        return $this->successResponse([
            'id' => (string) $upload->id,
            'client_upload_id' => $upload->client_upload_id,
            'entity_type' => $upload->entity_type,
            'entity_id' => $upload->entity_id,
            'storage_path' => $upload->storage_path,
            'status' => $upload->status,
            'duplicate' => false,
        ], 'Attachment uploaded successfully.', 201);
    }
}
