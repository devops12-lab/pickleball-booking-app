<?php

namespace App\Console\Commands;

use App\Enums\BackupStatus;
use App\Enums\BackupType;
use App\Models\DatabaseBackup;
use App\Notifications\WeeklyDailyBackupReportNotification;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Notification;
use Throwable;

class SendWeeklyDailyBackupReportCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'database:backup-weekly-report
        {--email= : Override the notification recipient email address}
        {--days=7 : Number of days to include in the daily-backup report}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Send a weekly email report summarizing the past week of daily database backups.';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $rawRecipients = (string) ($this->option('email') ?: config('database-backup.notifications.email', ''));
        $recipients = array_values(array_unique(array_filter(
            array_map('trim', explode(',', $rawRecipients)),
            static fn (string $email): bool => $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) !== false,
        )));

        if ($recipients === []) {
            $this->warn('Skipped: DB_BACKUP_NOTIFICATION_EMAIL is not configured.');

            return self::SUCCESS;
        }

        $timezone = (string) config('database-backup.timezone', 'Asia/Manila');
        $days = max(1, (int) $this->option('days'));
        $periodEnd = CarbonImmutable::now($timezone);
        $periodStart = $periodEnd->subDays($days);

        $backups = DatabaseBackup::query()
            ->where('backup_type', BackupType::Daily->value)
            ->where('created_at', '>=', $periodStart->utc())
            ->orderByDesc('created_at')
            ->get();

        $completed = 0;
        $failed = 0;
        $inProgress = 0;
        $totalBytes = 0;
        $entries = [];

        foreach ($backups as $backup) {
            if ($backup->status === BackupStatus::Completed) {
                $completed++;
                $totalBytes += (int) ($backup->file_size ?? 0);
            } elseif ($backup->status === BackupStatus::Failed) {
                $failed++;
            } else {
                $inProgress++;
            }

            $entries[] = [
                'date' => $backup->created_at?->setTimezone($timezone)->format('M j, Y H:i') ?? '—',
                'filename' => (string) $backup->filename,
                'status' => strtoupper($backup->status->value),
                'size_human' => $this->formatBytes((int) ($backup->file_size ?? 0)),
                'duration_seconds' => $backup->duration_seconds !== null ? (int) $backup->duration_seconds : null,
                'error_message' => $backup->error_message,
            ];
        }

        $report = [
            'period_start' => $periodStart->format('M j, Y'),
            'period_end' => $periodEnd->format('M j, Y'),
            'timezone' => $timezone,
            'total' => $backups->count(),
            'completed' => $completed,
            'failed' => $failed,
            'in_progress' => $inProgress,
            'total_bytes' => $totalBytes,
            'entries' => $entries,
        ];

        try {
            foreach ($recipients as $recipient) {
                Notification::route('mail', $recipient)->notify(
                    new WeeklyDailyBackupReportNotification($report)
                );
            }
        } catch (Throwable $exception) {
            $this->error('Failed to queue weekly daily-backup report: '.$exception->getMessage());

            return self::FAILURE;
        }

        $recipientList = implode(', ', $recipients);
        $this->info("Weekly daily-backup report queued for {$recipientList} ({$backups->count()} daily backups summarized).");

        return self::SUCCESS;
    }

    private function formatBytes(int $bytes): string
    {
        if ($bytes <= 0) {
            return '0 B';
        }

        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $power = (int) min(floor(log($bytes, 1024)), count($units) - 1);

        return round($bytes / (1024 ** $power), 2).' '.$units[$power];
    }
}
