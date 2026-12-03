<?php

namespace App\Jobs;

use App\Enums\BackupStatus;
use App\Enums\DatabaseBackupAction;
use App\Models\DatabaseBackup;
use App\Services\DatabaseBackup\TelegramBackupStorageService;
use App\Services\DatabaseBackupAuditService;
use App\Services\DatabaseBackupService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class UploadDatabaseBackupToTelegramJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /**
     * @var list<int>
     */
    public array $backoff = [30, 120, 300];

    public int $timeout;

    public function __construct(
        public int $backupId,
    ) {
        $this->timeout = max(120, (int) config('database-backup.telegram.http_timeout', 300) + 60);
        $this->onQueue((string) config('database-backup.queue', 'database-backups'));
    }

    public function handle(TelegramBackupStorageService $telegramStorage): void
    {
        if (! $telegramStorage->isConfigured()) {
            return;
        }

        $backup = DatabaseBackup::query()->find($this->backupId);

        if (! $backup instanceof DatabaseBackup || $backup->status !== BackupStatus::Completed) {
            return;
        }

        if (data_get($backup->metadata, 'telegram.status') === 'uploaded') {
            return;
        }

        $telegramStorage->upload($backup);
    }

    public function failed(?Throwable $exception): void
    {
        $backup = DatabaseBackup::query()->find($this->backupId);

        if (! $backup instanceof DatabaseBackup) {
            return;
        }

        $sanitizedError = app(DatabaseBackupService::class)->sanitize(
            (string) ($exception?->getMessage() ?: 'Telegram backup upload failed.')
        );

        $backup->forceFill([
            'metadata' => array_merge((array) $backup->metadata, [
                'telegram' => array_merge((array) data_get($backup->metadata, 'telegram', []), [
                    'status' => 'failed',
                    'failed_at' => CarbonImmutable::now()->toIso8601String(),
                    'error' => $sanitizedError,
                ]),
            ]),
        ])->save();

        app(DatabaseBackupAuditService::class)->record(
            action: DatabaseBackupAction::TelegramUploadFailed,
            backup: $backup,
            metadata: [
                'filename' => $backup->filename,
                'error' => $sanitizedError,
            ],
        );

        app(TelegramBackupStorageService::class)->notifyFailure(
            $backup,
            "Local backup succeeded, but Telegram archive upload failed: {$sanitizedError}"
        );
    }
}
