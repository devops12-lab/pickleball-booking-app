<?php

namespace App\Services;

use App\Enums\BackupStatus;
use App\Enums\BackupType;
use App\Enums\DatabaseBackupAction;
use App\Jobs\UploadDatabaseBackupToTelegramJob;
use App\Models\DatabaseBackup;
use App\Models\User;
use App\Notifications\DatabaseBackupNotification;
use App\Services\DatabaseBackup\BackupDriverFactory;
use App\Services\DatabaseBackup\BackupException;
use App\Services\DatabaseBackup\DatabaseTarget;
use App\Services\DatabaseBackup\ProcessRunner;
use App\Services\DatabaseBackup\TelegramBackupStorageService;
use App\Support\Compat\NotificationService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Creates, uploads and deletes database backup records.
 *
 * Native utilities stream straight to a file; SQL contents are never held in
 * PHP memory and never sent to a queue payload.
 */
class DatabaseBackupService
{
    public function __construct(
        protected BackupDriverFactory $drivers,
        protected DatabaseBackupStorageService $storage,
        protected ProcessRunner $processRunner,
        protected DatabaseBackupAuditService $audit,
        protected TelegramBackupStorageService $telegramStorage,
    ) {}

    /**
     * Create a pending backup record for the active connection.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function createRecord(BackupType $type, ?int $userId = null, array $metadata = []): DatabaseBackup
    {
        $this->ensureEnabled();

        $target = DatabaseTarget::fromConnection();

        if (! $target->isBackupable()) {
            throw new BackupException(
                'In-memory SQLite databases cannot be backed up. Configure a file based SQLite database or use MySQL / PostgreSQL.'
            );
        }

        $filename = $this->storage->generateFilename($target, $type);

        return DatabaseBackup::create([
            'filename' => $filename,
            'database_driver' => $target->engine,
            'database_name' => $target->database,
            'backup_type' => $type,
            'storage_disk' => $this->storage->diskName(),
            'storage_path' => $this->storage->relativePath($filename),
            'status' => BackupStatus::Pending,
            'created_by' => $userId,
            'metadata' => array_merge([
                'engine_label' => $target->engineLabel(),
                'requested_at' => CarbonImmutable::now()->toIso8601String(),
            ], $metadata),
        ]);
    }

    /**
     * Execute a pending backup record.
     *
     * The operation is guarded by a cache lock so two workers can never dump
     * or restore at the same time, even when queued twice.
     */
    public function run(DatabaseBackup $backup): DatabaseBackup
    {
        if ($backup->status === BackupStatus::Completed) {
            return $backup;
        }

        if ($backup->status !== BackupStatus::Pending) {
            throw new BackupException('Only pending backups can be executed.');
        }

        $lock = Cache::lock(
            "database-backup:run:{$backup->id}",
            (int) config('database-backup.locks.backup_ttl', 7200)
        );

        if (! $lock->get()) {
            throw new BackupException('Another backup operation is already running.');
        }

        $target = DatabaseTarget::fromConnection();
        $startedAt = CarbonImmutable::now();

        try {
            if ($target->engine !== $backup->database_driver) {
                throw new BackupException(
                    "This backup was created for {$backup->database_driver} but the application now uses {$target->engine}."
                );
            }

            $driver = $this->drivers->forDriver($target->engine);
            $driver->verify();

            $backup->forceFill([
                'status' => BackupStatus::Processing,
                'started_at' => $startedAt,
                'error_message' => null,
            ])->save();

            $outputPath = $this->prepareOutput($backup);

            try {
                $result = $this->processRunner->run(
                    command: $driver->dumpCommand($target, $outputPath),
                    environment: $driver->environment($target),
                    stdoutPath: $driver->dumpWritesToStdout() ? $outputPath : null,
                    timeout: (int) config('database-backup.timeouts.backup', 3600),
                );

                if (! $result->successful()) {
                    throw new BackupException($result->failureMessage());
                }

                if (! is_file($outputPath)) {
                    throw new BackupException('The database utility did not produce a backup file.');
                }

                $fileSize = (int) filesize($outputPath);

                // A native dump can exit 0 while writing an empty or truncated
                // file. Never record one of those as a completed backup.
                $this->assertDumpIsComplete($target->engine, $outputPath, $fileSize);

                $checksum = hash_file('sha256', $outputPath) ?: null;

                $this->storage->storeGenerated($backup->storage_path, $outputPath);
            } finally {
                if (is_file($outputPath)) {
                    @unlink($outputPath);
                }
            }

            $backup->forceFill([
                'status' => BackupStatus::Completed,
                'file_size' => $fileSize,
                'checksum_sha256' => $checksum,
                'completed_at' => CarbonImmutable::now(),
                'duration_seconds' => $this->durationSince($startedAt),
                'error_message' => null,
                'metadata' => array_merge((array) $backup->metadata, [
                    'engine' => $target->engine,
                    'engine_label' => $target->engineLabel(),
                    'database' => $target->database,
                    'checksum_algorithm' => 'sha256',
                ]),
            ])->save();

            $this->audit->record(
                action: $backup->backup_type === BackupType::Manual
                    ? DatabaseBackupAction::BackupCreated
                    : DatabaseBackupAction::BackupScheduled,
                backup: $backup,
                metadata: [
                    'filename' => $backup->filename,
                    'file_size' => $backup->file_size,
                    'backup_type' => $backup->backup_type->value,
                    'duration_seconds' => $backup->duration_seconds,
                ],
            );

            $this->notify(
                title: 'Database backup completed',
                message: "{$backup->backup_type->label()} backup of {$backup->database_name} completed successfully.",
                level: 'success',
                context: ['backup_uuid' => $backup->uuid],
            );

            if ($this->telegramStorage->isConfigured() && (bool) config('database-backup.telegram.auto_upload', true)) {
                UploadDatabaseBackupToTelegramJob::dispatch($backup->id);
            }

            return $backup->refresh();
        } catch (Throwable $exception) {
            $this->markFailed($backup, $startedAt, $exception);

            throw $exception instanceof BackupException
                ? $exception
                : new BackupException($exception->getMessage(), 0, $exception);
        } finally {
            $lock->release();
        }
    }

    /**
     * Persist an uploaded .sql file as a completed backup.
     */
    public function upload(UploadedFile $file, ?User $user = null): DatabaseBackup
    {
        $this->ensureEnabled();

        if (! $file->isValid()) {
            throw new BackupException('The uploaded SQL file could not be read.');
        }

        $originalName = mb_substr($file->getClientOriginalName(), 0, 255);

        if (! in_array(strtolower($file->getClientOriginalExtension()), (array) config('database-backup.allowed_extensions', ['sql']), true)) {
            throw new BackupException('Only .sql backup files may be uploaded.');
        }

        $maxBytes = (int) config('database-backup.max_upload_size', 51200) * 1024;

        if ($file->getSize() > $maxBytes) {
            throw new BackupException('The uploaded backup exceeds the maximum allowed size.');
        }

        $target = DatabaseTarget::fromConnection();
        $detectedEngine = $this->storage->detectEngine($file->getRealPath());

        $filename = $this->storage->generateFilename($target, BackupType::Uploaded);
        $relativePath = $this->storage->relativePath($filename);
        $storedPath = $this->storage->stagingPath($filename);
        $checksum = hash_file('sha256', $file->getRealPath()) ?: null;

        $source = @fopen($file->getRealPath(), 'rb');
        $destination = @fopen($storedPath, 'wb');

        if ($source === false || $destination === false) {
            if (is_resource($source)) {
                fclose($source);
            }

            @unlink($storedPath);

            throw new BackupException('The uploaded SQL file could not be read or stored.');
        }

        try {
            $copied = stream_copy_to_stream($source, $destination);
        } finally {
            fclose($source);
            fclose($destination);
        }

        if ($copied === false || ! is_file($storedPath)) {
            @unlink($storedPath);

            throw new BackupException('The uploaded SQL file could not be stored.');
        }

        try {
            $this->storage->putFromPath($relativePath, $storedPath);
        } finally {
            @unlink($storedPath);
        }

        $backup = DatabaseBackup::create([
            'filename' => $filename,
            'original_filename' => $originalName,
            'database_driver' => $detectedEngine ?? 'unknown',
            'database_name' => $target->database,
            'backup_type' => BackupType::Uploaded,
            'storage_disk' => $this->storage->diskName(),
            'storage_path' => $relativePath,
            'file_size' => (int) filesize($file->getRealPath()),
            'checksum_sha256' => $checksum,
            'status' => BackupStatus::Completed,
            'started_at' => CarbonImmutable::now(),
            'completed_at' => CarbonImmutable::now(),
            'duration_seconds' => 0,
            'created_by' => $user?->id,
            'metadata' => [
                'engine_label' => $target->engineLabel(),
                'detected_engine' => $detectedEngine,
                'source' => 'upload',
                'checksum_algorithm' => 'sha256',
            ],
        ]);

        $this->audit->record(
            action: DatabaseBackupAction::BackupUploaded,
            backup: $backup,
            user: $user,
            metadata: [
                'filename' => $filename,
                'original_filename' => $originalName,
                'file_size' => $backup->file_size,
                'detected_engine' => $detectedEngine,
            ],
        );

        return $backup;
    }

    /**
     * Delete a backup file and mark the record as deleted.
     *
     * Uploaded and manual backups are only ever removed explicitly; the
     * retention job calls this method for eligible scheduled backups.
     */
    public function delete(DatabaseBackup $backup, ?User $user = null, string $reason = 'manual'): void
    {
        if ($backup->isBusy()) {
            throw new BackupException('A backup that is still pending or running cannot be deleted.');
        }

        if ($backup->status === BackupStatus::Deleted) {
            return;
        }

        if ($this->storage->exists($backup->storage_path)) {
            $this->storage->delete($backup->storage_path);

            if ($this->storage->exists($backup->storage_path)) {
                throw new BackupException('The backup file could not be removed from storage.');
            }
        }

        $backup->forceFill([
            'status' => BackupStatus::Deleted,
            'metadata' => array_merge((array) $backup->metadata, [
                'deleted_at' => CarbonImmutable::now()->toIso8601String(),
                'deleted_reason' => $reason,
            ]),
        ])->save();

        $this->audit->record(
            action: DatabaseBackupAction::BackupDeleted,
            backup: $backup,
            user: $user,
            metadata: [
                'filename' => $backup->filename,
                'backup_type' => $backup->backup_type->value,
                'reason' => $reason,
            ],
        );
    }

    /**
     * The configured private disk, exposed for the download endpoint.
     */
    public function disk(): Filesystem
    {
        return $this->storage->disk();
    }

    public function storage(): DatabaseBackupStorageService
    {
        return $this->storage;
    }

    public function ensureEnabled(): void
    {
        if (! (bool) config('database-backup.enabled', true)) {
            throw new BackupException('Database backups are disabled in the application configuration.');
        }
    }

    /**
     * Decide where the native utility writes the dump.
     *
     * Every dump is written to a temporary staging file first and only moved
     * into storage once it has been validated, so a partial or corrupt dump can
     * never become the file a backup record points at.
     */
    private function prepareOutput(DatabaseBackup $backup): string
    {
        $this->storage->ensureDirectoryExists();

        return $this->storage->stagingPath($backup->filename);
    }

    /**
     * Reject empty or structurally truncated dumps.
     *
     * Native tools can exit successfully while producing an empty file, and a
     * truncated SQLite dump may still end with COMMIT; while containing no
     * table definitions at all. Both would otherwise be stored as completed
     * backups that silently fail (or destroy data) on restore.
     */
    private function assertDumpIsComplete(string $engine, string $path, int $size): void
    {
        if ($size <= 0) {
            throw new BackupException('The database utility produced an empty backup file.');
        }

        $tail = $this->readFileTail($path, 8192);

        $completionMarkerFound = match ($engine) {
            'sqlite' => str_ends_with(rtrim($tail), 'COMMIT;'),
            'mysql' => str_contains($tail, 'Dump completed'),
            'postgresql' => str_contains($tail, 'PostgreSQL database dump complete'),
            default => true,
        };

        if (! $completionMarkerFound) {
            throw new BackupException('The database utility produced an incomplete backup file.');
        }

        [$hasTableDefinitions, $referencesTables] = $this->scanDump($path);

        if (! $hasTableDefinitions && $referencesTables) {
            throw new BackupException('The backup file references tables but contains no table definitions.');
        }
    }

    /**
     * Stream the dump once and look for table definitions and table references.
     *
     * @return array{0: bool, 1: bool}
     */
    private function scanDump(string $path): array
    {
        $handle = @fopen($path, 'rb');

        if ($handle === false) {
            throw new BackupException('The backup file could not be read.');
        }

        $hasTableDefinitions = false;
        $referencesTables = false;
        $carry = '';

        try {
            while (! feof($handle)) {
                $chunk = (string) fread($handle, 65536);

                if ($chunk === '') {
                    break;
                }

                $buffer = strtolower($carry.$chunk);

                $hasTableDefinitions = $hasTableDefinitions || str_contains($buffer, 'create table');
                $referencesTables = $referencesTables
                    || str_contains($buffer, 'create index')
                    || str_contains($buffer, 'create unique index')
                    || str_contains($buffer, 'insert into');

                // Overlap chunks so a needle split across the border is still found.
                $carry = substr($buffer, -32);

                if ($hasTableDefinitions && $referencesTables) {
                    break;
                }
            }
        } finally {
            fclose($handle);
        }

        return [$hasTableDefinitions, $referencesTables];
    }

    private function readFileTail(string $path, int $bytes): string
    {
        $size = (int) filesize($path);
        $length = min($bytes, $size);
        $handle = @fopen($path, 'rb');

        if ($handle === false) {
            return '';
        }

        try {
            fseek($handle, max(0, $size - $length));

            return (string) fread($handle, $length);
        } finally {
            fclose($handle);
        }
    }

    private function markFailed(DatabaseBackup $backup, CarbonImmutable $startedAt, Throwable $exception): void
    {
        $backup->forceFill([
            'status' => BackupStatus::Failed,
            'completed_at' => CarbonImmutable::now(),
            'duration_seconds' => $this->durationSince($startedAt),
            'error_message' => $this->sanitize($exception->getMessage()),
        ])->save();

        $this->audit->record(
            action: DatabaseBackupAction::BackupFailed,
            backup: $backup,
            metadata: [
                'filename' => $backup->filename,
                'error' => $this->sanitize($exception->getMessage()),
            ],
        );

        $this->notify(
            title: 'Database backup failed',
            message: "The backup of {$backup->database_name} failed.",
            level: 'error',
            context: ['backup_uuid' => $backup->uuid, 'error' => $this->sanitize($exception->getMessage())],
        );

        $this->telegramStorage->notifyFailure($backup, $this->sanitize($exception->getMessage()));
    }

    private function durationSince(CarbonImmutable $startedAt): int
    {
        // diffInSeconds() returns a float in Carbon 3; round explicitly so the
        // int cast never triggers a precision deprecation.
        return (int) max(0, round($startedAt->diffInSeconds(CarbonImmutable::now())));
    }

    /**
     * Remove server paths and truncate messages before they are persisted.
     */
    public function sanitize(string $message): string
    {
        $message = str_replace(
            [base_path().DIRECTORY_SEPARATOR, base_path(), storage_path()],
            ['', '[app]', '[storage]'],
            $message
        );

        return mb_substr(trim($message), 0, 2000);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function notify(string $title, string $message, string $level, array $context = []): void
    {
        // A failure is also an in-app alert for the Super Admins, so it shows in their bell.
        if ($level === 'error') {
            try {
                NotificationService::notifyAdmins(
                    null,
                    'platform',
                    'backup_failed',
                    $title,
                    $message,
                    '/database-backups',
                );
            } catch (Throwable) {
                // In-app alerts must never fail a backup.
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
                // Notifications must never fail a backup or restore operation.
            }
        }
    }
}
