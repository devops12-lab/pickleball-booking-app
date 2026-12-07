<?php

namespace App\Http\Controllers\Api\V1\Sysadmin;

use App\Http\Controllers\Controller;
use App\Http\Traits\ApiResponse;
use App\Models\AuditLog;
use App\Services\AuditLogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class SystemOperationsController extends Controller
{
    use ApiResponse;

    public function __construct(
        private readonly AuditLogService $auditLogs,
    ) {}

    public function clearCache(Request $request): JsonResponse
    {
        Artisan::call('cache:clear');
        Artisan::call('view:clear');

        $this->auditLogs->log(
            action: 'sysadmin.ops.cache_cleared',
            user: $request->user(),
        );

        return $this->successResponse(
            data: ['cleared' => ['cache', 'views']],
            message: 'Application cache cleared.'
        );
    }

    public function failedJobs(Request $request): JsonResponse
    {
        if (! Schema::hasTable('failed_jobs')) {
            return $this->successResponse(
                data: ['items' => [], 'total' => 0],
                message: 'Failed jobs table not present.'
            );
        }

        $perPage = min(max($request->integer('per_page', 25), 1), 100);
        $jobs = DB::table('failed_jobs')
            ->select(['id', 'uuid', 'connection', 'queue', 'failed_at', 'exception'])
            ->orderByDesc('id')
            ->paginate($perPage);

        $items = collect($jobs->items())->map(static function (object $job): array {
            $firstLine = strtok((string) $job->exception, "\n") ?: '';

            return [
                'id' => $job->id,
                'uuid' => $job->uuid,
                'connection' => $job->connection,
                'queue' => $job->queue,
                'failed_at' => $job->failed_at,
                'summary' => mb_substr($firstLine, 0, 300),
            ];
        })->all();

        return $this->successResponse(
            data: [
                'items' => $items,
                'pagination' => [
                    'current_page' => $jobs->currentPage(),
                    'last_page' => $jobs->lastPage(),
                    'per_page' => $jobs->perPage(),
                    'total' => $jobs->total(),
                ],
            ],
            message: 'Failed jobs retrieved.'
        );
    }

    public function retryFailedJob(Request $request, string $id): JsonResponse
    {
        Artisan::call('queue:retry', ['id' => [$id]]);

        $this->auditLogs->log(
            action: 'sysadmin.ops.failed_job_retried',
            user: $request->user(),
            newValues: ['job_id' => $id],
        );

        return $this->successResponse(
            data: ['job_id' => $id, 'output' => trim(Artisan::output())],
            message: 'Failed job retry triggered.'
        );
    }

    public function forgetFailedJob(Request $request, string $id): JsonResponse
    {
        if ($id === 'all') {
            Artisan::call('queue:flush');
        } else {
            Artisan::call('queue:forget', ['id' => $id]);
        }

        $this->auditLogs->log(
            action: 'sysadmin.ops.failed_job_removed',
            user: $request->user(),
            newValues: ['job_id' => $id],
        );

        return $this->successResponse(
            data: ['job_id' => $id, 'output' => trim(Artisan::output())],
            message: 'Failed job removed.'
        );
    }

    public function pruneAuditLogs(Request $request): JsonResponse
    {
        $pretend = $request->boolean('pretend', false);

        Artisan::call('model:prune', [
            '--model' => [AuditLog::class],
            '--pretend' => $pretend,
        ]);

        $output = trim(Artisan::output());

        if (! $pretend) {
            $this->auditLogs->log(
                action: 'sysadmin.ops.audit_logs_pruned',
                user: $request->user(),
                newValues: ['retention_days' => (int) config('audit.retention_days', 90)],
            );
        }

        return $this->successResponse(
            data: [
                'pretend' => $pretend,
                'retention_days' => (int) config('audit.retention_days', 90),
                'output' => $output,
            ],
            message: $pretend ? 'Audit log prune dry-run complete.' : 'Expired audit logs pruned.'
        );
    }

    public function sendWeeklyBackupReport(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => [
                'sometimes',
                'nullable',
                'string',
                'max:1000',
                static function (string $attribute, mixed $value, \Closure $fail): void {
                    if ($value === null || trim((string) $value) === '') {
                        return;
                    }

                    foreach (array_map('trim', explode(',', (string) $value)) as $email) {
                        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                            $fail('Enter one or more valid email addresses separated by commas.');

                            return;
                        }
                    }
                },
            ],
        ]);

        $params = [];
        if (filled($validated['email'] ?? null)) {
            $params['--email'] = $validated['email'];
        }

        try {
            $exitCode = Artisan::call('database:backup-weekly-report', $params);
            $output = trim(Artisan::output());
        } catch (Throwable $exception) {
            return $this->errorResponse(
                message: 'Failed to trigger weekly backup report: '.$exception->getMessage(),
                code: Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        if ($exitCode !== 0) {
            return $this->errorResponse(
                message: $output !== '' ? $output : 'Weekly backup report command failed.',
                code: Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        $this->auditLogs->log(
            action: 'sysadmin.ops.weekly_backup_report_sent',
            user: $request->user(),
            newValues: ['output' => $output],
        );

        return $this->successResponse(
            data: ['output' => $output],
            message: 'Weekly daily-backup report command executed.'
        );
    }

    public function sweepOrphanedBackups(Request $request): JsonResponse
    {
        Artisan::call('backups:sweep');
        $output = trim(Artisan::output());

        $this->auditLogs->log(
            action: 'sysadmin.ops.backups_swept',
            user: $request->user(),
            newValues: ['output' => $output],
        );

        return $this->successResponse(
            data: ['output' => $output],
            message: 'Orphaned backup sweep executed.'
        );
    }
}
