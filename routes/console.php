<?php

use App\Models\AuditLog;
use App\Models\ErrorLog;
use App\Services\Sysadmin\SystemHealthService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::call(static function (): void {
    Cache::put(SystemHealthService::SCHEDULER_HEARTBEAT_KEY, now()->toIso8601String(), 600);
})->everyMinute()->name('sysadmin-scheduler-heartbeat');

Schedule::command('sanctum:prune-expired --hours=24')->daily();

Schedule::command('model:prune', ['--model' => [AuditLog::class]])
    ->dailyAt('03:30')
    ->timezone((string) config('database-backup.timezone', 'Asia/Manila'))
    ->when(static fn (): bool => (bool) config('audit.prune_enabled', true))
    ->withoutOverlapping(30)
    ->onOneServer();

Schedule::command('model:prune', ['--model' => [ErrorLog::class]])
    ->dailyAt('03:45')
    ->timezone((string) config('database-backup.timezone', 'Asia/Manila'))
    ->when(static fn (): bool => (bool) config('error-log.prune_enabled', true))
    ->withoutOverlapping(30)
    ->onOneServer();

Schedule::command('sync:prune-change-logs')
    ->dailyAt('04:00')
    ->timezone((string) config('database-backup.timezone', 'Asia/Manila'))
    ->when(static fn (): bool => (bool) config('sync.tracking_enabled', false))
    ->withoutOverlapping(30)
    ->onOneServer();

/*
|--------------------------------------------------------------------------
| Database Backups
|--------------------------------------------------------------------------
| The schedule runner is minute based so administrators can change the
| daily / weekly / monthly execution time in the database at runtime. Every
| schedule row is still respected and disabled rows are skipped.
*/
Schedule::command('database:backup-schedule-run')
    ->everyMinute()
    ->withoutOverlapping(30)
    ->onOneServer();

Schedule::command('database:backup-cleanup')
    ->dailyAt('04:30')
    ->timezone((string) config('database-backup.timezone', 'Asia/Manila'))
    ->withoutOverlapping(30)
    ->onOneServer();

Schedule::command('database:backup-weekly-report')
    ->weeklyOn(
        (int) config('database-backup.notifications.weekly_report_day', 1),
        (string) config('database-backup.notifications.weekly_report_time', '08:00'),
    )
    ->timezone((string) config('database-backup.timezone', 'Asia/Manila'))
    ->when(static fn (): bool => (bool) config('database-backup.notifications.weekly_report_enabled', true))
    ->withoutOverlapping(30)
    ->onOneServer();

// Booking, event and trial-ending reminders. Each goes out once.
Schedule::command('notifications:send-reminders')
    ->hourly()
    ->withoutOverlapping(30)
    ->onOneServer();

// Waitlist offers and unpaid spots that ran out go to the next player.
Schedule::command('open-play:release-spots')
    ->everyMinute()
    ->withoutOverlapping(10)
    ->onOneServer();

// Scheduled feed posts tell the people they tag once they go live.
Schedule::command('feed:notify-tags')
    ->everyMinute()
    ->withoutOverlapping(10)
    ->onOneServer();

/*
|--------------------------------------------------------------------------
| Subscription Lifecycle
|--------------------------------------------------------------------------
*/
Schedule::command('subscriptions:generate-renewals')
    ->dailyAt('06:00')
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('subscriptions:process-downgrades')
    ->dailyAt('06:15')
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('subscriptions:process-expiration')
    ->dailyAt('06:30')
    ->withoutOverlapping()
    ->onOneServer();
