<?php

use App\Enums\BackupFrequency;
use App\Jobs\CreateDatabaseBackupJob;
use App\Models\DatabaseBackupSchedule;
use App\Services\DatabaseBackupScheduleService;
use App\Services\DatabaseBackupService;
use Carbon\CarbonImmutable;
use Database\Seeders\PlatformAdminSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->seed(PlatformAdminSeeder::class);

    $this->admin = databaseBackupAdmin();
    $this->schedules = app(DatabaseBackupScheduleService::class);
});

test('the default schedules are created once with 02:00 Asia/Manila and retention defaults', function (): void {
    $schedules = $this->schedules->ensureDefaults();

    expect($schedules)->toHaveCount(4);

    $daily = $schedules->first(fn (DatabaseBackupSchedule $schedule): bool => $schedule->frequency === BackupFrequency::Daily);
    $weekly = $schedules->first(fn (DatabaseBackupSchedule $schedule): bool => $schedule->frequency === BackupFrequency::Weekly);
    $monthly = $schedules->first(fn (DatabaseBackupSchedule $schedule): bool => $schedule->frequency === BackupFrequency::Monthly);
    $yearly = $schedules->first(fn (DatabaseBackupSchedule $schedule): bool => $schedule->frequency === BackupFrequency::Yearly);

    expect($daily->retention_count)->toBe(7)
        ->and($weekly->retention_count)->toBe(4)
        ->and($monthly->retention_count)->toBe(12)
        ->and($yearly->retention_count)->toBe(5)
        ->and($yearly->month_of_year)->toBe(1)
        ->and($yearly->day_of_month)->toBe(1);

    foreach ([$daily, $weekly, $monthly, $yearly] as $schedule) {
        expect($schedule->execution_time)->toBe('02:00')
            ->and($schedule->timezone)->toBe('Asia/Manila')
            ->and($schedule->next_run_at->setTimezone('Asia/Manila')->format('H:i'))->toBe('02:00');
    }

    $this->schedules->ensureDefaults();

    $this->assertDatabaseCount('database_backup_schedules', 4);
});

test('the default enabled flag comes from configuration', function (): void {
    config(['database-backup.schedules.daily.enabled' => false]);

    $schedules = $this->schedules->ensureDefaults();

    $daily = $schedules->first(fn (DatabaseBackupSchedule $schedule): bool => $schedule->frequency === BackupFrequency::Daily);

    expect($daily->is_enabled)->toBeFalse();
});

test('a daily schedule advances to the next day once 02:00 Asia/Manila has passed', function (): void {
    $schedule = new DatabaseBackupSchedule([
        'frequency' => BackupFrequency::Daily,
        'execution_time' => '02:00',
        'timezone' => 'Asia/Manila',
    ]);

    $before = CarbonImmutable::parse('2026-03-10 01:00:00', 'Asia/Manila');
    $after = CarbonImmutable::parse('2026-03-10 02:30:00', 'Asia/Manila');

    expect($this->schedules->nextRunAt($schedule, $before)->toIso8601String())->toBe('2026-03-09T18:00:00+00:00')
        ->and($this->schedules->nextRunAt($schedule, $after)->toIso8601String())->toBe('2026-03-10T18:00:00+00:00');
});

test('a weekly schedule targets the configured weekday at 02:00 Asia/Manila', function (): void {
    $schedule = new DatabaseBackupSchedule([
        'frequency' => BackupFrequency::Weekly,
        'execution_time' => '02:00',
        'day_of_week' => 1,
        'timezone' => 'Asia/Manila',
    ]);

    $from = CarbonImmutable::parse('2026-03-11 12:00:00', 'Asia/Manila');
    $next = $this->schedules->nextRunAt($schedule, $from);
    $nextLocal = $next->setTimezone('Asia/Manila');

    expect($nextLocal->dayOfWeek)->toBe(1)
        ->and($nextLocal->format('H:i'))->toBe('02:00')
        ->and($next->toIso8601String())->toBe('2026-03-15T18:00:00+00:00')
        ->and($next->greaterThan($from))->toBeTrue();
});

test('a monthly schedule clamps to the last day of a shorter month in Asia/Manila', function (): void {
    $schedule = new DatabaseBackupSchedule([
        'frequency' => BackupFrequency::Monthly,
        'execution_time' => '02:00',
        'day_of_month' => 31,
        'timezone' => 'Asia/Manila',
    ]);

    $from = CarbonImmutable::parse('2026-02-01 00:00:00', 'Asia/Manila');
    $next = $this->schedules->nextRunAt($schedule, $from);

    expect($next->setTimezone('Asia/Manila')->toDateTimeString())->toBe('2026-02-28 02:00:00')
        ->and($next->toIso8601String())->toBe('2026-02-27T18:00:00+00:00');
});

test('a yearly schedule runs on January 1 at 02:00 Asia/Manila and advances after execution', function (): void {
    $schedule = new DatabaseBackupSchedule([
        'frequency' => BackupFrequency::Yearly,
        'execution_time' => '02:00',
        'month_of_year' => 1,
        'day_of_month' => 1,
        'timezone' => 'Asia/Manila',
    ]);

    $before = CarbonImmutable::parse('2026-01-01 01:00:00', 'Asia/Manila');
    $after = CarbonImmutable::parse('2026-01-01 02:00:00', 'Asia/Manila');

    expect($this->schedules->nextRunAt($schedule, $before)->toIso8601String())->toBe('2025-12-31T18:00:00+00:00')
        ->and($this->schedules->nextRunAt($schedule, $after)->toIso8601String())->toBe('2026-12-31T18:00:00+00:00');
});

test('a yearly schedule clamps Feb 29 to Feb 28 on non-leap years and preserves Feb 29 on leap years', function (): void {
    $schedule = new DatabaseBackupSchedule([
        'frequency' => BackupFrequency::Yearly,
        'execution_time' => '02:00',
        'month_of_year' => 2,
        'day_of_month' => 29,
        'timezone' => 'Asia/Manila',
    ]);

    $nonLeapFrom = CarbonImmutable::parse('2026-01-15 00:00:00', 'Asia/Manila');
    $leapFrom = CarbonImmutable::parse('2028-01-15 00:00:00', 'Asia/Manila');

    expect($this->schedules->nextRunAt($schedule, $nonLeapFrom)->setTimezone('Asia/Manila')->toDateTimeString())
        ->toBe('2026-02-28 02:00:00')
        ->and($this->schedules->nextRunAt($schedule, $leapFrom)->setTimezone('Asia/Manila')->toDateTimeString())
        ->toBe('2028-02-29 02:00:00');
});

test('the schedule times are evaluated in the configured timezone and respect per-schedule overrides', function (): void {
    config(['database-backup.timezone' => 'Africa/Lagos']);

    $fromConfig = new DatabaseBackupSchedule([
        'frequency' => BackupFrequency::Daily,
        'execution_time' => '03:30',
    ]);

    $withExplicitTimezone = new DatabaseBackupSchedule([
        'frequency' => BackupFrequency::Daily,
        'execution_time' => '02:00',
        'timezone' => 'Asia/Manila',
    ]);

    $from = CarbonImmutable::parse('2026-03-10 00:00:00', 'UTC');

    expect($this->schedules->nextRunAt($fromConfig, $from)->toIso8601String())->toBe('2026-03-10T02:30:00+00:00')
        ->and($this->schedules->nextRunAt($withExplicitTimezone, $from)->toIso8601String())->toBe('2026-03-10T18:00:00+00:00');
});

test('a schedule uses its own timezone over the configured default', function (): void {
    config(['database-backup.timezone' => 'UTC']);

    $schedule = new DatabaseBackupSchedule([
        'frequency' => BackupFrequency::Daily,
        'execution_time' => '09:00',
        'timezone' => 'Asia/Manila',
    ]);

    $from = CarbonImmutable::parse('2026-03-10 00:00:00', 'UTC');

    expect($this->schedules->nextRunAt($schedule, $from)->toIso8601String())->toBe('2026-03-10T01:00:00+00:00');
});

test('changing a schedule timezone moves its next run', function (): void {
    $this->schedules->ensureDefaults();

    $daily = DatabaseBackupSchedule::query()->where('frequency', 'daily')->firstOrFail();

    $this->actingAs($this->admin)
        ->patchJson('/api/v1/sysadmin/backup-schedules/'.$daily->id, [
            'execution_time' => '09:00',
            'timezone' => 'Asia/Manila',
        ])
        ->assertOk()
        ->assertJsonPath('data.timezone', 'Asia/Manila');

    expect($daily->fresh()->next_run_at->utc()->format('H:i:s'))->toBe('01:00:00');
});

test('weekday and month names are normalised to their numeric values', function (): void {
    expect($this->schedules->normalizeDayOfWeek('Monday'))->toBe(1)
        ->and($this->schedules->normalizeDayOfWeek('sunday'))->toBe(0)
        ->and($this->schedules->normalizeDayOfWeek('6'))->toBe(6)
        ->and($this->schedules->normalizeMonthOfYear('January'))->toBe(1)
        ->and($this->schedules->normalizeMonthOfYear('december'))->toBe(12)
        ->and($this->schedules->normalizeMonthOfYear('7'))->toBe(7);
});

test('invalid weekday, monthly day, yearly month, and time values are rejected', function (): void {
    expect(fn () => $this->schedules->normalizeDayOfWeek(9))->toThrow(InvalidArgumentException::class);
    expect(fn () => $this->schedules->normalizeDayOfWeek('funday'))->toThrow(InvalidArgumentException::class);
    expect(fn () => $this->schedules->normalizeDayOfMonth(0))->toThrow(InvalidArgumentException::class);
    expect(fn () => $this->schedules->normalizeMonthOfYear(0))->toThrow(InvalidArgumentException::class);
    expect(fn () => $this->schedules->normalizeMonthOfYear(13))->toThrow(InvalidArgumentException::class);
    expect(fn () => $this->schedules->normalizeMonthOfYear('smarch'))->toThrow(InvalidArgumentException::class);
    expect(fn () => $this->schedules->normalizeTime('25:00'))->toThrow(InvalidArgumentException::class);
});

test('only enabled schedules in the past are due', function (): void {
    $this->schedules->ensureDefaults();

    DatabaseBackupSchedule::query()->update(['next_run_at' => now()->addDay()]);

    $daily = DatabaseBackupSchedule::query()->where('frequency', 'daily')->firstOrFail();
    $weekly = DatabaseBackupSchedule::query()->where('frequency', 'weekly')->firstOrFail();

    $daily->forceFill(['next_run_at' => now()->subMinute(), 'is_enabled' => true])->save();
    $weekly->forceFill(['next_run_at' => now()->subMinute(), 'is_enabled' => false])->save();

    $due = $this->schedules->dueSchedules();

    expect($due)->toHaveCount(1)
        ->and($due->first()->frequency)->toBe(BackupFrequency::Daily);
});

test('an administrator can update a schedule', function (): void {
    $this->schedules->ensureDefaults();

    $schedule = DatabaseBackupSchedule::query()->where('frequency', 'weekly')->firstOrFail();

    $this->actingAs($this->admin)
        ->patchJson('/api/v1/sysadmin/backup-schedules/'.$schedule->id, [
            'execution_time' => '05:45',
            'day_of_week' => 'Friday',
            'is_enabled' => false,
            'retention_count' => 20,
        ])
        ->assertOk()
        ->assertJsonPath('data.execution_time', '05:45')
        ->assertJsonPath('data.day_of_week', 5)
        ->assertJsonPath('data.is_enabled', false)
        ->assertJsonPath('data.retention_count', 20);

    expect($schedule->fresh()->is_enabled)->toBeFalse();
});

test('an invalid schedule update is rejected', function (): void {
    $this->schedules->ensureDefaults();

    $schedule = DatabaseBackupSchedule::query()->where('frequency', 'weekly')->firstOrFail();

    $this->actingAs($this->admin)
        ->patchJson('/api/v1/sysadmin/backup-schedules/'.$schedule->id, ['execution_time' => '25:99'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('execution_time');

    $this->actingAs($this->admin)
        ->patchJson('/api/v1/sysadmin/backup-schedules/'.$schedule->id, ['day_of_week' => 9])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('day_of_week');

    $this->actingAs($this->admin)
        ->patchJson('/api/v1/sysadmin/backup-schedules/'.$schedule->id, ['retention_count' => 0])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('retention_count');

    $yearly = DatabaseBackupSchedule::query()->where('frequency', 'yearly')->firstOrFail();

    $this->actingAs($this->admin)
        ->patchJson('/api/v1/sysadmin/backup-schedules/'.$yearly->id, ['month_of_year' => 13])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('month_of_year');
});

test('an administrator can update the yearly schedule month and day', function (): void {
    $this->schedules->ensureDefaults();

    $yearly = DatabaseBackupSchedule::query()->where('frequency', 'yearly')->firstOrFail();

    $this->actingAs($this->admin)
        ->patchJson('/api/v1/sysadmin/backup-schedules/'.$yearly->id, [
            'month_of_year' => 'June',
            'day_of_month' => 15,
            'execution_time' => '02:00',
            'timezone' => 'Asia/Manila',
            'retention_count' => 10,
        ])
        ->assertOk()
        ->assertJsonPath('data.month_of_year', 6)
        ->assertJsonPath('data.day_of_month', 15)
        ->assertJsonPath('data.execution_time', '02:00')
        ->assertJsonPath('data.timezone', 'Asia/Manila')
        ->assertJsonPath('data.retention_count', 10);
});

test('the schedule command dispatches daily, weekly, monthly, and yearly backups when simultaneously due at 02:00 Asia/Manila', function (): void {
    Queue::fake();

    $this->schedules->ensureDefaults();

    DatabaseBackupSchedule::query()->update([
        'next_run_at' => now()->subMinute(),
        'is_enabled' => true,
    ]);

    $this->mock(DatabaseBackupService::class, function ($mock): void {
        $mock->shouldReceive('createRecord')
            ->times(4)
            ->andReturnUsing(fn ($type) => makeDatabaseBackup(['backup_type' => $type->value]));
    });

    $this->artisan('database:backup-schedule-run')->assertSuccessful();

    Queue::assertPushed(CreateDatabaseBackupJob::class, 4);

    foreach (DatabaseBackupSchedule::query()->get() as $schedule) {
        expect($schedule->last_run_at)->not->toBeNull()
            ->and($schedule->next_run_at->isFuture())->toBeTrue()
            ->and($schedule->next_run_at->setTimezone('Asia/Manila')->format('H:i'))->toBe('02:00');
    }
});

test('the manual backup command accepts the yearly type', function (): void {
    Queue::fake();

    $this->mock(DatabaseBackupService::class, function ($mock): void {
        $mock->shouldReceive('createRecord')
            ->once()
            ->andReturnUsing(fn () => makeDatabaseBackup(['backup_type' => 'yearly']));
    });

    $this->artisan('database:backup', ['--type' => 'yearly'])->assertSuccessful();

    Queue::assertPushed(CreateDatabaseBackupJob::class, 1);
});

test('the schedule command dispatches every due backup', function (): void {
    Queue::fake();

    $this->schedules->ensureDefaults();

    DatabaseBackupSchedule::query()->update(['next_run_at' => now()->addDay()]);

    $daily = DatabaseBackupSchedule::query()->where('frequency', 'daily')->firstOrFail();
    $daily->forceFill(['next_run_at' => now()->subMinute(), 'is_enabled' => true])->save();

    $this->mock(DatabaseBackupService::class, function ($mock): void {
        $mock->shouldReceive('createRecord')
            ->once()
            ->andReturnUsing(fn () => makeDatabaseBackup(['backup_type' => 'daily']));
    });

    $this->artisan('database:backup-schedule-run')->assertSuccessful();

    Queue::assertPushed(CreateDatabaseBackupJob::class, 1);

    $daily->refresh();

    expect($daily->last_run_at)->not->toBeNull()
        ->and($daily->next_run_at->isFuture())->toBeTrue();
});

test('the schedule command does nothing when backups are disabled', function (): void {
    Queue::fake();

    config(['database-backup.enabled' => false]);

    $this->schedules->ensureDefaults();

    $this->mock(DatabaseBackupService::class, function ($mock): void {
        $mock->shouldNotReceive('createRecord');
    });

    $this->artisan('database:backup-schedule-run')->assertSuccessful();

    Queue::assertNothingPushed();
});
