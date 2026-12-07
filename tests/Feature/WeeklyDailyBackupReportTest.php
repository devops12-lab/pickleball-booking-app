<?php

use App\Enums\BackupStatus;
use App\Enums\BackupType;
use App\Models\DatabaseBackup;
use App\Notifications\WeeklyDailyBackupReportNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

describe('Weekly Daily-Backup Report Email', function (): void {
    test('sends weekly summary email of the past 7 days of daily backups to the configured notification email', function (): void {
        Notification::fake();
        config(['database-backup.notifications.email' => 'ops@courtflex.online']);

        // Two completed daily backups + one failed daily backup within the past 7 days
        DatabaseBackup::create([
            'filename' => 'daily-1.sql',
            'database_driver' => 'mysql',
            'database_name' => 'courtflex',
            'backup_type' => BackupType::Daily,
            'storage_disk' => 'local',
            'storage_path' => 'database-backups/daily-1.sql',
            'file_size' => 1024 * 1024,
            'status' => BackupStatus::Completed,
            'duration_seconds' => 2,
            'created_at' => now()->subDays(1),
        ]);

        DatabaseBackup::create([
            'filename' => 'daily-2.sql',
            'database_driver' => 'mysql',
            'database_name' => 'courtflex',
            'backup_type' => BackupType::Daily,
            'storage_disk' => 'local',
            'storage_path' => 'database-backups/daily-2.sql',
            'file_size' => 2 * 1024 * 1024,
            'status' => BackupStatus::Completed,
            'duration_seconds' => 3,
            'created_at' => now()->subDays(3),
        ]);

        DatabaseBackup::create([
            'filename' => 'daily-failed.sql',
            'database_driver' => 'mysql',
            'database_name' => 'courtflex',
            'backup_type' => BackupType::Daily,
            'storage_disk' => 'local',
            'storage_path' => 'database-backups/daily-failed.sql',
            'file_size' => 0,
            'status' => BackupStatus::Failed,
            'error_message' => 'mysqldump timed out',
            'created_at' => now()->subDays(2),
        ]);

        // Manual backup and >7-day-old daily backup should be excluded
        DatabaseBackup::create([
            'filename' => 'manual-1.sql',
            'database_driver' => 'mysql',
            'database_name' => 'courtflex',
            'backup_type' => BackupType::Manual,
            'storage_disk' => 'local',
            'storage_path' => 'database-backups/manual-1.sql',
            'file_size' => 5 * 1024 * 1024,
            'status' => BackupStatus::Completed,
            'created_at' => now()->subDay(),
        ]);

        $old = DatabaseBackup::create([
            'filename' => 'daily-old.sql',
            'database_driver' => 'mysql',
            'database_name' => 'courtflex',
            'backup_type' => BackupType::Daily,
            'storage_disk' => 'local',
            'storage_path' => 'database-backups/daily-old.sql',
            'file_size' => 1024 * 1024,
            'status' => BackupStatus::Completed,
        ]);
        $old->forceFill(['created_at' => now()->subDays(10)])->save();

        $this->artisan('database:backup-weekly-report')
            ->assertSuccessful();

        Notification::assertSentTo(
            new AnonymousNotifiable,
            WeeklyDailyBackupReportNotification::class,
            function (WeeklyDailyBackupReportNotification $notification, array $channels, AnonymousNotifiable $notifiable): bool {
                return $notifiable->routes['mail'] === 'ops@courtflex.online'
                    && $notification->report['total'] === 3
                    && $notification->report['completed'] === 2
                    && $notification->report['failed'] === 1
                    && $notification->report['total_bytes'] === 3 * 1024 * 1024;
            }
        );
    });

    test('skips gracefully when DB_BACKUP_NOTIFICATION_EMAIL is not configured', function (): void {
        Notification::fake();
        config(['database-backup.notifications.email' => null]);

        $this->artisan('database:backup-weekly-report')
            ->expectsOutputToContain('DB_BACKUP_NOTIFICATION_EMAIL is not configured')
            ->assertSuccessful();

        Notification::assertNothingSent();
    });

    test('delivers weekly report to multiple comma-separated email recipients', function (): void {
        Notification::fake();
        config(['database-backup.notifications.email' => 'ops1@courtflex.online, ops2@courtflex.online']);

        $this->artisan('database:backup-weekly-report')
            ->expectsOutputToContain('ops1@courtflex.online, ops2@courtflex.online')
            ->assertSuccessful();

        Notification::assertSentTo(
            new AnonymousNotifiable,
            WeeklyDailyBackupReportNotification::class,
            fn ($n, $channels, $notifiable): bool => $notifiable->routes['mail'] === 'ops1@courtflex.online'
        );

        Notification::assertSentTo(
            new AnonymousNotifiable,
            WeeklyDailyBackupReportNotification::class,
            fn ($n, $channels, $notifiable): bool => $notifiable->routes['mail'] === 'ops2@courtflex.online'
        );
    });
});
