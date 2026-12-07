<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class WeeklyDailyBackupReportNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * @param  array{
     *     period_start: string,
     *     period_end: string,
     *     timezone: string,
     *     total: int,
     *     completed: int,
     *     failed: int,
     *     in_progress: int,
     *     total_bytes: int,
     *     entries: list<array{
     *         date: string,
     *         filename: string,
     *         status: string,
     *         size_human: string,
     *         duration_seconds: int|null,
     *         error_message: string|null
     *     }>
     * }  $report
     */
    public function __construct(public array $report)
    {
        $this->onQueue((string) config('mail.queue', 'default'));
    }

    /**
     * Get the notification's delivery channels.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        $appName = (string) config('app.name', 'CourtFlex');
        $hasIssues = $this->report['failed'] > 0 || $this->report['total'] === 0;
        $statusLabel = $hasIssues ? 'Attention Needed' : 'Healthy';

        $mail = (new MailMessage)
            ->subject("[{$appName}] Weekly Daily-Backup Report ({$statusLabel}) — {$this->report['period_start']} to {$this->report['period_end']}")
            ->greeting('Weekly Database Backup Report')
            ->line("Summary of daily database backups from {$this->report['period_start']} to {$this->report['period_end']} ({$this->report['timezone']}):")
            ->line("• Total daily backups: {$this->report['total']}")
            ->line("• Completed: {$this->report['completed']} | Failed: {$this->report['failed']} | In progress: {$this->report['in_progress']}")
            ->line('• Combined size: '.$this->formatBytes($this->report['total_bytes']));

        if ($this->report['total'] === 0) {
            $mail->line('Warning: No daily database backups were recorded during the past 7 days.');
        } else {
            $mail->line('Daily backup breakdown:');

            foreach ($this->report['entries'] as $entry) {
                $duration = $entry['duration_seconds'] !== null ? "{$entry['duration_seconds']}s" : '—';
                $line = "- {$entry['date']} | {$entry['status']} | {$entry['size_human']} | {$duration} | {$entry['filename']}";

                if ($entry['error_message'] !== null && $entry['error_message'] !== '') {
                    $line .= " (Error: {$entry['error_message']})";
                }

                $mail->line($line);
            }
        }

        return $mail->line("This is an automated weekly backup digest from {$appName}.");
    }

    /**
     * Get the array representation of the notification.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return $this->report;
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
