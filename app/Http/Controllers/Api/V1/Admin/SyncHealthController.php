<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Traits\ApiResponse;
use App\Models\SyncConflict;
use App\Models\SyncDevice;
use App\Models\SyncOperation;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * Offline sync at a glance, for Admins: how changes from devices fared over the last day,
 * what's waiting for review and why, and devices still holding unsent work. Counts and
 * names only; no change contents.
 */
class SyncHealthController extends Controller
{
    use ApiResponse;

    public function index(): JsonResponse
    {
        $since = now()->subDay();

        $byStatus = SyncOperation::query()
            ->where('created_at', '>=', $since)
            ->select('status', DB::raw('count(*) as total'))
            ->groupBy('status')
            ->pluck('total', 'status')
            ->map(fn ($n): int => (int) $n);

        $byType = SyncOperation::query()
            ->where('created_at', '>=', $since)
            ->whereIn('status', [SyncOperation::STATUS_REJECTED, SyncOperation::STATUS_FAILED, SyncOperation::STATUS_CONFLICT])
            ->select('entity_type', 'status', DB::raw('count(*) as total'))
            ->groupBy('entity_type', 'status')
            ->get()
            ->map(fn ($row): array => ['entity_type' => $row->entity_type, 'status' => $row->status, 'total' => (int) $row->total])
            ->values();

        $openByReason = SyncConflict::query()
            ->where('status', SyncConflict::STATUS_OPEN)
            ->select('reason', DB::raw('count(*) as total'), DB::raw('min(created_at) as oldest'))
            ->groupBy('reason')
            ->get()
            ->map(fn ($row): array => ['reason' => $row->reason, 'total' => (int) $row->total, 'oldest' => $row->oldest === null ? null : (string) $row->oldest])
            ->values();

        $devices = SyncDevice::query()
            ->with('user:id,name')
            ->whereNull('revoked_at')
            ->where(fn ($q) => $q->where('pending_count', '>', 0)->orWhere('failed_count', '>', 0)->orWhere('conflict_count', '>', 0))
            ->orderByDesc('pending_count')
            ->limit(50)
            ->get()
            ->map(fn (SyncDevice $d): array => [
                'user' => $d->user === null ? null : ['id' => (string) $d->user->id, 'name' => $d->user->name],
                'device_id' => $d->device_id,
                'device_name' => $d->device_name,
                'platform' => $d->platform,
                'pending' => (int) $d->pending_count,
                'failed' => (int) $d->failed_count,
                'conflicts' => (int) $d->conflict_count,
                'reported_at' => $d->queue_reported_at?->toIso8601String(),
                'last_seen_at' => $d->last_seen_at?->toIso8601String(),
                // Holding work and not heard from for a day: worth a call to the venue.
                'stale' => $d->last_seen_at === null || $d->last_seen_at->lt($since),
            ])
            ->values();

        $total = max(1, $byStatus->sum());

        return $this->successResponse([
            'window_hours' => 24,
            'operations' => [
                'total' => (int) $byStatus->sum(),
                'by_status' => $byStatus,
                'applied_rate' => round(((int) ($byStatus[SyncOperation::STATUS_APPLIED] ?? 0)) / $total, 3),
                'problems_by_type' => $byType,
            ],
            'open_conflicts' => [
                'total' => (int) $openByReason->sum('total'),
                'by_reason' => $openByReason,
            ],
            'devices_with_unsent_work' => $devices,
            'sync_enabled' => (bool) config('sync.enabled'),
        ], 'Sync health retrieved.');
    }
}
