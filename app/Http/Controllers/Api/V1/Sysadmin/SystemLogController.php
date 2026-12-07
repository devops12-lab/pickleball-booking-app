<?php

namespace App\Http\Controllers\Api\V1\Sysadmin;

use App\Http\Controllers\Controller;
use App\Http\Traits\ApiResponse;
use App\Models\AuditLog;
use App\Models\DatabaseBackupAuditLog;
use App\Models\DatabaseRestoreLog;
use App\Models\EmailDeliveryLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SystemLogController extends Controller
{
    use ApiResponse;

    private const MAX_LOG_BYTES = 200 * 1024;

    public function audit(Request $request): JsonResponse
    {
        $perPage = min(max($request->integer('per_page', 25), 1), 100);
        $query = AuditLog::query()->with('user:id,name,email')->latest('id');

        if ($request->filled('action')) {
            $query->where('action', (string) $request->input('action'));
        }

        if ($request->filled('entity_type')) {
            $query->where('entity_type', (string) $request->input('entity_type'));
        }

        if ($request->filled('user_id')) {
            $query->where('user_id', $request->integer('user_id'));
        }

        if ($request->filled('from')) {
            $query->where('created_at', '>=', (string) $request->input('from'));
        }

        if ($request->filled('to')) {
            $query->where('created_at', '<=', (string) $request->input('to'));
        }

        if ($request->filled('search')) {
            $search = mb_strtolower(trim((string) $request->input('search')));
            $query->where(function ($sub) use ($search): void {
                $sub->whereRaw('LOWER(action) LIKE ?', ['%'.$search.'%'])
                    ->orWhereRaw('LOWER(entity_type) LIKE ?', ['%'.$search.'%'])
                    ->orWhereRaw('LOWER(ip_address) LIKE ?', ['%'.$search.'%']);
            });
        }

        $logs = $query->paginate($perPage);

        return $this->successResponse(
            data: [
                'items' => $logs->items(),
                'pagination' => [
                    'current_page' => $logs->currentPage(),
                    'last_page' => $logs->lastPage(),
                    'per_page' => $logs->perPage(),
                    'total' => $logs->total(),
                ],
                'retention_days' => (int) config('audit.retention_days', 90),
                'prune_enabled' => (bool) config('audit.prune_enabled', true),
            ],
            message: 'Audit logs retrieved.'
        );
    }

    public function email(Request $request): JsonResponse
    {
        $perPage = min(max($request->integer('per_page', 25), 1), 100);
        $query = EmailDeliveryLog::query()->latest('id');

        if ($request->filled('status')) {
            $query->where('status', (string) $request->input('status'));
        }

        if ($request->filled('provider')) {
            $query->where('provider', (string) $request->input('provider'));
        }

        if ($request->filled('recipient')) {
            $recipient = mb_strtolower(trim((string) $request->input('recipient')));
            $query->whereRaw('LOWER(recipient) LIKE ?', ['%'.$recipient.'%']);
        }

        $logs = $query->paginate($perPage);

        return $this->successResponse(
            data: [
                'items' => $logs->items(),
                'pagination' => [
                    'current_page' => $logs->currentPage(),
                    'last_page' => $logs->lastPage(),
                    'per_page' => $logs->perPage(),
                    'total' => $logs->total(),
                ],
            ],
            message: 'Email delivery logs retrieved.'
        );
    }

    public function backups(Request $request): JsonResponse
    {
        $perPage = min(max($request->integer('per_page', 25), 1), 100);

        $auditLogs = DatabaseBackupAuditLog::query()->latest('id')->paginate($perPage);
        $restoreLogs = DatabaseRestoreLog::query()->latest('id')->limit(20)->get();

        return $this->successResponse(
            data: [
                'audit_logs' => [
                    'items' => $auditLogs->items(),
                    'pagination' => [
                        'current_page' => $auditLogs->currentPage(),
                        'last_page' => $auditLogs->lastPage(),
                        'per_page' => $auditLogs->perPage(),
                        'total' => $auditLogs->total(),
                    ],
                ],
                'recent_restores' => $restoreLogs,
            ],
            message: 'Backup and restore logs retrieved.'
        );
    }

    public function application(Request $request): JsonResponse
    {
        $limit = min(max($request->integer('lines', 100), 10), 500);
        $levelFilter = strtoupper(trim((string) $request->input('level', '')));
        $searchFilter = mb_strtolower(trim((string) $request->input('search', '')));
        $logPath = $this->resolveApplicationLogPath();

        if ($logPath === null || ! is_readable($logPath)) {
            $defaultChannel = (string) config('logging.default', 'stack');
            $activeChannels = $defaultChannel === 'stack'
                ? array_values(array_filter(array_map('trim', (array) config('logging.channels.stack.channels', []))))
                : [$defaultChannel];
            $fileLoggingEnabled = array_intersect($activeChannels, ['single', 'daily', 'monthly']) !== [];
            $logLevel = (string) (config('logging.channels.daily.level')
                ?? config('logging.channels.single.level')
                ?? 'warning');

            $message = $fileLoggingEnabled
                ? sprintf(
                    'No application log entries recorded yet (clean). Logging to [%s] at level "%s" — file is created on the first %s/error event.',
                    implode(', ', $activeChannels),
                    $logLevel,
                    $logLevel,
                )
                : sprintf(
                    'No application log file found. Active log channel is "%s" (file logging disabled — set LOG_CHANNEL=stack and LOG_STACK=stderr,daily to persist logs).',
                    $defaultChannel,
                );

            return $this->successResponse(
                data: [
                    'file' => 'storage/logs/laravel.log',
                    'exists' => false,
                    'size_bytes' => 0,
                    'entries' => [],
                ],
                message: $message
            );
        }

        $relativeFile = 'storage/logs/'.basename($logPath);
        $size = (int) filesize($logPath);
        $readBytes = min($size, self::MAX_LOG_BYTES);
        $handle = fopen($logPath, 'rb');

        if ($handle === false) {
            return $this->errorResponse(message: 'Unable to open application log file.');
        }

        try {
            if ($size > $readBytes) {
                fseek($handle, $size - $readBytes);
            }

            $raw = (string) fread($handle, max(1, $readBytes));
        } finally {
            fclose($handle);
        }

        $lines = preg_split('/\r\n|\r|\n/', $raw) ?: [];
        $entries = [];

        foreach ($lines as $line) {
            if (trim($line) === '') {
                continue;
            }

            if ($levelFilter !== '' && ! str_contains(strtoupper($line), ".{$levelFilter}:")) {
                continue;
            }

            $redacted = $this->redactSecrets($line);

            if ($searchFilter !== '' && ! str_contains(mb_strtolower($redacted), $searchFilter)) {
                continue;
            }

            $entries[] = $redacted;
        }

        $entries = array_slice($entries, -$limit);

        return $this->successResponse(
            data: [
                'file' => $relativeFile,
                'exists' => true,
                'size_bytes' => $size,
                'entries' => array_values($entries),
            ],
            message: 'Application log tail retrieved.'
        );
    }

    /**
     * Resolve the most recently modified Laravel application log file
     * (supports both daily `laravel-YYYY-MM-DD.log` and `single` `laravel.log`).
     */
    private function resolveApplicationLogPath(): ?string
    {
        $candidates = glob(storage_path('logs/laravel*.log')) ?: [];
        $files = array_values(array_filter($candidates, static fn (string $path): bool => is_file($path)));

        if ($files === []) {
            return null;
        }

        usort($files, static fn (string $a, string $b): int => (filemtime($b) ?: 0) <=> (filemtime($a) ?: 0));

        return $files[0];
    }

    private function redactSecrets(string $line): string
    {
        $patterns = [
            '/(Bearer\s+)[A-Za-z0-9|._\-]{12,}/i' => '$1[REDACTED]',
            '/((?:password|passwd|secret|token|api_key|app_key)\s*[=:]\s*)["\']?[^\s"\',;]+["\']?/i' => '$1[REDACTED]',
            '/(base64:)[A-Za-z0-9+\/=]{16,}/' => '$1[REDACTED]',
        ];

        return (string) preg_replace(array_keys($patterns), array_values($patterns), $line);
    }
}
