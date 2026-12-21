<?php

namespace App\Console\Commands;

use App\Models\SyncChangeLog;
use Illuminate\Console\Command;

class PruneSyncChangeLogsCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'sync:prune-change-logs {--days= : Override retention days from config} {--chunk=1000 : Rows deleted per batch}';

    /**
     * @var string
     */
    protected $description = 'Prune sync_change_logs older than the configured retention window in safe chunked batches.';

    public function handle(): int
    {
        $days = (int) ($this->option('days') ?: config('sync.change_log_retention_days', 30));
        $chunkSize = max(100, (int) $this->option('chunk'));
        $cutoff = now()->subDays(max(1, $days));

        $totalDeleted = 0;

        do {
            $ids = SyncChangeLog::query()
                ->where('created_at', '<', $cutoff)
                ->orderBy('sequence')
                ->limit($chunkSize)
                ->pluck('sequence');

            if ($ids->isEmpty()) {
                break;
            }

            $deleted = SyncChangeLog::query()
                ->whereIn('sequence', $ids)
                ->delete();

            $totalDeleted += $deleted;
        } while ($ids->count() === $chunkSize);

        $this->info("Pruned {$totalDeleted} sync_change_logs entries older than {$days} days.");

        return self::SUCCESS;
    }
}
