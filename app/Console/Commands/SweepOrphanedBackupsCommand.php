<?php

namespace App\Console\Commands;

use App\Enums\BackupStatus;
use App\Enums\DatabaseBackupAction;
use App\Models\DatabaseBackup;
use App\Services\DatabaseBackupAuditService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

#[Signature('backups:sweep {--minutes= : Age in minutes after which a running backup is treated as orphaned} {--dry-run : Report the orphaned backups without changing them}')]
#[Description('Mark backups a stopped worker left in "processing" as failed.')]
class SweepOrphanedBackupsCommand extends Command
{
    /**
     * A backup row only leaves processing when the job reaches its end, so a
     * worker killed mid-run (deploy, restart, OOM) leaves the row there for
     * good. Anything older than the queue timeout can no longer be running.
     */
    public function handle(DatabaseBackupAuditService $audit): int
    {
        $minutes = (int) ($this->option('minutes') ?? config('database-backup.sweep_after_minutes', 90));

        if ($minutes < 1) {
            $this->error('The sweep age must be at least one minute.');

            return self::FAILURE;
        }

        $cutoff = now()->subMinutes($minutes);

        $orphans = DatabaseBackup::query()
            ->where('status', BackupStatus::Processing->value)
            ->where(fn (Builder $query) => $query
                ->where('started_at', '<', $cutoff)
                ->orWhereNull('started_at'))
            ->get();

        if ($orphans->isEmpty()) {
            $this->info("No backups have been processing for more than {$minutes} minutes.");

            return self::SUCCESS;
        }

        $dryRun = (bool) $this->option('dry-run');

        foreach ($orphans as $backup) {
            $message = 'The backup was interrupted before it finished: the worker stopped while it was running. Start the backup again.';

            $this->warn(
                ($dryRun ? '[dry run] would fail' : 'Failed').
                " backup #{$backup->id} ({$backup->filename}) started ".
                ($backup->started_at?->toDateTimeString() ?? 'unknown time').'.'
            );

            if ($dryRun) {
                continue;
            }

            $backup->forceFill([
                'status' => BackupStatus::Failed,
                'completed_at' => now(),
                'duration_seconds' => $backup->started_at
                    ? max(0, (int) $backup->started_at->diffInSeconds(now()))
                    : null,
                'error_message' => $message,
            ])->save();

            $audit->record(
                action: DatabaseBackupAction::BackupFailed,
                backup: $backup,
                metadata: [
                    'filename' => $backup->filename,
                    'error' => $message,
                    'reason' => 'orphaned_processing_sweep',
                    'sweep_after_minutes' => $minutes,
                ],
            );
        }

        return self::SUCCESS;
    }
}
