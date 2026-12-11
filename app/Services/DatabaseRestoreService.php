<?php

namespace App\Services;

use App\Enums\BackupStatus;
use App\Enums\BackupType;
use App\Enums\DatabaseBackupAction;
use App\Enums\RestoreStatus;
use App\Jobs\RestoreDatabaseBackupJob;
use App\Models\DatabaseBackup;
use App\Models\DatabaseRestoreLog;
use App\Models\User;
use App\Notifications\DatabaseBackupNotification;
use App\Services\DatabaseBackup\BackupDriverFactory;
use App\Services\DatabaseBackup\BackupException;
use App\Services\DatabaseBackup\DatabaseTarget;
use App\Services\DatabaseBackup\ProcessRunner;
use App\Support\Compat\NotificationService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Validates and performs database restores.
 *
 * A restore is only queued after every guard passes: the backup must be
 * completed, its engine must match the active connection, its checksum must
 * still match, and the administrator must have typed the target database name.
 */
class DatabaseRestoreService
{
    public function __construct(
        protected DatabaseBackupService $backups,
        protected DatabaseBackupStorageService $storage,
        protected BackupDriverFactory $drivers,
        protected ProcessRunner $processRunner,
        protected DatabaseBackupAuditService $audit,
    ) {}

    /**
     * Validate a restore request and queue the restore job.
     *
     * @throws BackupException
     */
    public function initiate(
        DatabaseBackup $backup,
        User $user,
        string $confirmation,
        bool $acknowledge,
    ): DatabaseRestoreLog {
        $this->backups->ensureEnabled();

        if (! (bool) config('database-backup.restore.enabled', true)) {
            throw new BackupException('Database restores are disabled in the application configuration.');
        }

        if ($backup->status !== BackupStatus::Completed) {
            throw new BackupException('Only completed backups can be restored.');
        }

        $target = DatabaseTarget::fromConnection();

        if ($backup->database_driver !== $target->engine) {
            throw new BackupException(
                "This backup was created for the [{$backup->database_driver}] engine but the active database uses [{$target->engine}]. Restores require a matching engine."
            );
        }

        if (! $acknowledge) {
            throw new BackupException('The restore acknowledgement must be accepted.');
        }

        $trimmedConfirmation = trim($confirmation);
        $matchesDatabase = hash_equals($target->database, $trimmedConfirmation);
        $matchesKeyword = hash_equals('RESTORE', $trimmedConfirmation);

        if (! $matchesDatabase && ! $matchesKeyword) {
            throw new BackupException('Type RESTORE or the target database name to confirm.');
        }

        if (! $this->storage->exists($backup->storage_path)) {
            throw new BackupException('The backup file is missing from storage.');
        }

        $size = $this->storage->size($backup->storage_path);
        $maxBytes = (int) config('database-backup.max_upload_size', 51200) * 1024;

        if ($size > $maxBytes) {
            throw new BackupException('The backup file exceeds the maximum size allowed for restores.');
        }

        if ($backup->checksum_sha256 !== null) {
            $actual = $this->storage->checksum($backup->storage_path);

            if ($actual === null || ! hash_equals($backup->checksum_sha256, $actual)) {
                throw new BackupException('The backup checksum does not match the recorded value. The file may have been modified.');
            }
        }

        if (! $target->isBackupable()) {
            throw new BackupException(
                'In-memory SQLite databases cannot be restored. Configure a file based SQLite database or use MySQL / PostgreSQL.'
            );
        }

        $busy = DatabaseRestoreLog::query()
            ->whereIn('restore_status', [RestoreStatus::Pending->value, RestoreStatus::Processing->value])
            ->exists();

        if ($busy) {
            throw new BackupException('Another database restore is already pending or running.');
        }

        $log = DatabaseRestoreLog::create([
            'database_backup_id' => $backup->id,
            'original_filename' => $backup->original_filename ?? $backup->filename,
            'database_driver' => $target->engine,
            'database_name' => $target->database,
            'restore_status' => RestoreStatus::Pending,
            'executed_by' => $user->id,
            'metadata' => [
                'backup_uuid' => $backup->uuid,
                'confirmation_verified' => true,
                'checksum_verified' => $backup->checksum_sha256 !== null,
                'requested_at' => CarbonImmutable::now()->toIso8601String(),
            ],
        ]);

        $this->audit->record(
            action: DatabaseBackupAction::RestoreInitiated,
            backup: $backup,
            user: $user,
            metadata: [
                'restore_uuid' => $log->uuid,
                'database' => $target->database,
                'engine' => $target->engine,
            ],
        );

        if ((bool) config('database-backup.execute_synchronously', true)) {
            return $this->run($log);
        }

        RestoreDatabaseBackupJob::dispatch($log->id)->onQueue((string) config('database-backup.queue', 'database-backups'));

        return $log;
    }

    /**
     * Execute a queued restore.
     */
    public function run(DatabaseRestoreLog $log): DatabaseRestoreLog
    {
        $log->refresh();

        if ($log->restore_status === RestoreStatus::Completed) {
            return $log;
        }

        if ($log->restore_status !== RestoreStatus::Pending) {
            throw new BackupException('Only pending restores can be executed.');
        }

        $lock = Cache::lock(
            'database-backup:restore',
            (int) config('database-backup.locks.restore_ttl', 7200)
        );

        if (! $lock->get()) {
            throw new BackupException('Another database restore is already running.');
        }

        $startedAt = CarbonImmutable::now();
        $backup = $log->backup;
        $temporaryPath = null;
        $maintenanceEnabled = false;

        try {
            if (! $backup instanceof DatabaseBackup) {
                throw new BackupException('The backup referenced by this restore no longer exists.');
            }

            $target = DatabaseTarget::fromConnection();

            if ($log->database_driver !== $target->engine) {
                throw new BackupException(
                    "The active database engine [{$target->engine}] no longer matches the backup engine [{$log->database_driver}]."
                );
            }

            $driver = $this->drivers->forDriver($target->engine);
            $driver->verify();

            $log->forceFill([
                'restore_status' => RestoreStatus::Processing,
                'started_at' => $startedAt,
                'error_message' => null,
            ])->save();

            if ((bool) config('database-backup.restore.safety_backup', true)) {
                $this->takeSafetyBackup($log);
            }

            if ((bool) config('database-backup.restore.maintenance_mode', false)) {
                Artisan::call('down', ['--render' => 'errors::503']);
                $maintenanceEnabled = true;
            }

            $copy = $this->storage->localCopy($backup->storage_path, $backup->filename);
            $temporaryPath = $copy['cleanup'] ? $copy['path'] : null;

            $preservedBackups = $this->snapshotBackupHistory();
            $preservedLog = $log->fresh()?->getAttributes() ?? $log->getAttributes();
            $backupUuid = $backup->uuid;

            $result = $this->processRunner->run(
                command: $driver->restoreCommand($target),
                environment: $driver->environment($target),
                stdinPath: $copy['path'],
                timeout: (int) config('database-backup.timeouts.restore', 3600),
            );

            if (! $result->successful()) {
                throw new BackupException($result->failureMessage());
            }

            DB::reconnect();

            $this->restorePreservedBackupHistory($preservedBackups);
            $restoredBackup = DatabaseBackup::query()->where('uuid', $backupUuid)->first();

            $completedAt = CarbonImmutable::now();
            // diffInSeconds() returns a float in Carbon 3; round explicitly so
            // the int cast never triggers a precision deprecation.
            $durationSeconds = (int) max(0, round($startedAt->diffInSeconds($completedAt)));
            $completedMetadata = array_merge((array) $log->metadata, [
                'checksum_verified' => $backup->checksum_sha256 !== null,
                'database' => $target->database,
                'engine' => $target->engine,
            ]);

            $log = $this->persistCompletedRestoreLog(
                preservedLog: $preservedLog,
                restoredBackupId: $restoredBackup?->id,
                completedAt: $completedAt,
                durationSeconds: $durationSeconds,
                metadata: $completedMetadata,
            );

            $this->audit->record(
                action: DatabaseBackupAction::RestoreCompleted,
                backup: $restoredBackup ?? $backup,
                metadata: [
                    'restore_uuid' => $log->uuid,
                    'duration_seconds' => $log->duration_seconds,
                ],
            );

            $this->notify(
                title: 'Database restore completed',
                message: "The database {$log->database_name} was restored successfully.",
                level: 'success',
                context: ['restore_uuid' => $log->uuid],
            );

            return $log->refresh();
        } catch (Throwable $exception) {
            $log->forceFill([
                'restore_status' => RestoreStatus::Failed,
                'completed_at' => CarbonImmutable::now(),
                'duration_seconds' => (int) max(0, round($startedAt->diffInSeconds(CarbonImmutable::now()))),
                'error_message' => $this->backups->sanitize($exception->getMessage()),
            ])->save();

            $this->audit->record(
                action: DatabaseBackupAction::RestoreFailed,
                backup: $backup instanceof DatabaseBackup ? $backup : null,
                metadata: [
                    'restore_uuid' => $log->uuid,
                    'error' => $this->backups->sanitize($exception->getMessage()),
                ],
            );

            $this->notify(
                title: 'Database restore failed',
                message: "The restore of {$log->database_name} failed.",
                level: 'error',
                context: ['restore_uuid' => $log->uuid, 'error' => $this->backups->sanitize($exception->getMessage())],
            );

            throw $exception instanceof BackupException
                ? $exception
                : new BackupException($exception->getMessage(), 0, $exception);
        } finally {
            if ($temporaryPath !== null && is_file($temporaryPath)) {
                @unlink($temporaryPath);
            }

            if ($maintenanceEnabled) {
                Artisan::call('up');
            }

            $lock->release();
        }
    }

    /**
     * Snapshot the live database_backups rows in memory before overwriting the
     * database so completed backups (and pre-restore safety backups) are never
     * rolled back to a stale "processing" state stored inside the SQL dump.
     *
     * @return list<array<string, mixed>>
     */
    private function snapshotBackupHistory(): array
    {
        return DB::table('database_backups')
            ->orderBy('id')
            ->get()
            ->map(static fn (object $row): array => (array) $row)
            ->values()
            ->all();
    }

    /**
     * Re-sync preserved backup history after a restore and heal any leftover
     * pending/processing rows that came from inside the restored SQL dump.
     *
     * @param  list<array<string, mixed>>  $preservedBackups
     */
    private function restorePreservedBackupHistory(array $preservedBackups): void
    {
        $existingUserIds = DB::table('users')->pluck('id')->all();
        $userIdLookup = array_flip($existingUserIds);

        foreach ($preservedBackups as $row) {
            $uuid = $row['uuid'] ?? null;

            if (! is_string($uuid) || $uuid === '') {
                continue;
            }

            $payload = $row;
            unset($payload['id']);

            if (isset($payload['created_by']) && ! isset($userIdLookup[$payload['created_by']])) {
                $payload['created_by'] = null;
            }

            DB::table('database_backups')->updateOrInsert(
                ['uuid' => $uuid],
                $payload,
            );
        }

        // Heal any remaining in-flight rows that were captured mid-dump inside the restored SQL file.
        $stuckRows = DatabaseBackup::query()
            ->whereIn('status', [BackupStatus::Pending->value, BackupStatus::Processing->value])
            ->get();

        foreach ($stuckRows as $stuck) {
            if ($stuck->storage_path !== '' && $this->storage->exists($stuck->storage_path)) {
                $stuck->forceFill([
                    'status' => BackupStatus::Completed,
                    'file_size' => $stuck->file_size ?? $this->storage->size($stuck->storage_path),
                    'completed_at' => $stuck->completed_at ?? $stuck->started_at ?? CarbonImmutable::now(),
                    'error_message' => null,
                ])->save();
            } else {
                $stuck->forceFill([
                    'status' => BackupStatus::Failed,
                    'completed_at' => CarbonImmutable::now(),
                    'error_message' => 'Backup was in progress when this restored snapshot was captured.',
                ])->save();
            }
        }
    }

    /**
     * Re-insert or update the restore log after the SQL dump overwrote the
     * database_restore_logs table.
     *
     * @param  array<string, mixed>  $preservedLog
     * @param  array<string, mixed>  $metadata
     */
    private function persistCompletedRestoreLog(
        array $preservedLog,
        ?int $restoredBackupId,
        CarbonImmutable $completedAt,
        int $durationSeconds,
        array $metadata,
    ): DatabaseRestoreLog {
        $uuid = (string) ($preservedLog['uuid'] ?? '');
        $executedBy = $preservedLog['executed_by'] ?? null;

        if ($executedBy !== null && ! DB::table('users')->where('id', $executedBy)->exists()) {
            $executedBy = null;
        }

        $now = CarbonImmutable::now()->toDateTimeString();

        DB::table('database_restore_logs')->updateOrInsert(
            ['uuid' => $uuid],
            [
                'database_backup_id' => $restoredBackupId,
                'original_filename' => $preservedLog['original_filename'] ?? null,
                'database_driver' => $preservedLog['database_driver'] ?? null,
                'database_name' => $preservedLog['database_name'] ?? null,
                'restore_status' => RestoreStatus::Completed->value,
                'executed_by' => $executedBy,
                'error_message' => null,
                'metadata' => json_encode($metadata),
                'started_at' => $preservedLog['started_at'] ?? $completedAt->toDateTimeString(),
                'completed_at' => $completedAt->toDateTimeString(),
                'duration_seconds' => $durationSeconds,
                'created_at' => $preservedLog['created_at'] ?? $now,
                'updated_at' => $now,
            ],
        );

        return DatabaseRestoreLog::query()->where('uuid', $uuid)->firstOrFail();
    }

    /**
     * The most recent restore, used by the monitoring endpoint.
     */
    public function latest(): ?DatabaseRestoreLog
    {
        return DatabaseRestoreLog::query()->latest('id')->first();
    }

    /**
     * Create and execute a manual backup before overwriting the database.
     */
    private function takeSafetyBackup(DatabaseRestoreLog $log): void
    {
        $safety = null;

        try {
            $safety = $this->backups->createRecord(
                type: BackupType::Manual,
                userId: $log->executed_by,
                metadata: [
                    'reason' => 'pre-restore safety backup',
                    'restore_uuid' => $log->uuid,
                ],
            );

            $this->backups->run($safety);

            $log->forceFill([
                'metadata' => array_merge((array) $log->metadata, [
                    'safety_backup_id' => $safety->id,
                    'safety_backup_uuid' => $safety->uuid,
                ]),
            ])->save();
        } catch (Throwable $exception) {
            $log->forceFill([
                'metadata' => array_merge((array) $log->metadata, [
                    'safety_backup_error' => $this->backups->sanitize($exception->getMessage()),
                ]),
            ])->save();

            if ((bool) config('database-backup.restore.require_safety_backup', false)) {
                throw new BackupException(
                    'The safety backup required before restoring failed: '.$this->backups->sanitize($exception->getMessage()),
                    0,
                    $exception
                );
            }
        }
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function notify(string $title, string $message, string $level, array $context = []): void
    {
        // A failed restore is also an in-app alert for the Super Admins.
        if ($level === 'error') {
            try {
                NotificationService::notifyAdmins(
                    null,
                    'platform',
                    'restore_failed',
                    $title,
                    $message,
                    '/database-backups',
                );
            } catch (Throwable) {
                // In-app alerts must never fail a restore.
            }
        }

        $rawEmails = (string) (config('database-backup.notifications.email') ?? '');
        $recipients = array_values(array_unique(array_filter(
            array_map('trim', explode(',', $rawEmails)),
            static fn (string $email): bool => $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) !== false,
        )));

        if ($recipients === []) {
            return;
        }

        foreach ($recipients as $recipient) {
            try {
                Notification::route('mail', $recipient)->notify(
                    new DatabaseBackupNotification($title, $message, $level, $context)
                );
            } catch (Throwable) {
                // Notifications must never fail a restore.
            }
        }
    }
}
