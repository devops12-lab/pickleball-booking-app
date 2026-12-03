<?php

namespace App\Console\Commands;

use App\Enums\BackupStatus;
use App\Jobs\UploadDatabaseBackupToTelegramJob;
use App\Models\DatabaseBackup;
use App\Services\DatabaseBackup\BackupException;
use App\Services\DatabaseBackup\TelegramBackupStorageService;
use App\Services\Telegram\TelegramBotException;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('telegram:backup-bot:sync {backup? : Backup ID or UUID (defaults to latest completed backup not yet archived)} {--sync : Upload in the current process instead of queueing} {--force : Re-upload even if already marked uploaded}')]
#[Description('Upload or retry uploading a completed database backup archive to Telegram storage.')]
class TelegramBackupSyncCommand extends Command
{
    public function handle(TelegramBackupStorageService $telegramStorage): int
    {
        if (! $telegramStorage->isConfigured()) {
            $this->error('Telegram backup storage is disabled or missing TELEGRAM_BACKUP_BOT_TOKEN / TELEGRAM_BACKUP_CHAT_ID.');

            return self::FAILURE;
        }

        $backup = $this->resolveBackup();

        if (! $backup instanceof DatabaseBackup) {
            $this->error('No matching completed database backup found to upload.');

            return self::FAILURE;
        }

        $alreadyUploaded = data_get($backup->metadata, 'telegram.status') === 'uploaded';

        if ($alreadyUploaded && ! (bool) $this->option('force')) {
            $this->info("Backup {$backup->filename} is already archived in Telegram. Pass --force to upload again.");

            return self::SUCCESS;
        }

        if ((bool) $this->option('sync')) {
            try {
                $result = $telegramStorage->upload($backup);
            } catch (BackupException|TelegramBotException $exception) {
                $this->error($exception->getMessage());

                return self::FAILURE;
            }

            $parts = (int) ($result['parts_count'] ?? 1);
            $size = TelegramBackupStorageService::formatBytes((int) ($result['compressed_size'] ?? 0));
            $this->info("Backup {$backup->filename} archived to Telegram ({$size}, {$parts} part(s)).");

            return self::SUCCESS;
        }

        if ($alreadyUploaded) {
            $metadata = (array) $backup->metadata;
            unset($metadata['telegram']);
            $backup->forceFill(['metadata' => $metadata])->save();
        }

        UploadDatabaseBackupToTelegramJob::dispatch($backup->id);
        $this->info("Queued Telegram archive upload for {$backup->filename} ({$backup->uuid}).");

        return self::SUCCESS;
    }

    private function resolveBackup(): ?DatabaseBackup
    {
        $identifier = $this->argument('backup');

        if (is_string($identifier) && trim($identifier) !== '') {
            $identifier = trim($identifier);

            return DatabaseBackup::query()
                ->where('status', BackupStatus::Completed->value)
                ->where(function ($query) use ($identifier): void {
                    if (ctype_digit($identifier)) {
                        $query->whereKey((int) $identifier);
                    } else {
                        $query->where('uuid', $identifier);
                    }
                })
                ->first();
        }

        return DatabaseBackup::query()
            ->completed()
            ->latest('id')
            ->get()
            ->first(static fn (DatabaseBackup $backup): bool => data_get($backup->metadata, 'telegram.status') !== 'uploaded');
    }
}
