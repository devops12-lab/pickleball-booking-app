<?php

use App\Enums\BackupStatus;
use App\Enums\DatabaseBackupAction;
use App\Models\DatabaseBackupAuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('fails a backup a stopped worker left in processing', function (): void {
    $backup = makeDatabaseBackup([
        'status' => BackupStatus::Processing->value,
        'started_at' => now()->subHours(3),
        'completed_at' => null,
        'duration_seconds' => null,
        'error_message' => null,
    ]);

    $this->artisan('backups:sweep')->assertSuccessful();

    $backup->refresh();

    expect($backup->status)->toBe(BackupStatus::Failed)
        ->and($backup->error_message)->toContain('interrupted')
        ->and($backup->completed_at)->not->toBeNull()
        ->and($backup->duration_seconds)->toBeGreaterThan(0);

    expect(DatabaseBackupAuditLog::query()
        ->where('action', DatabaseBackupAction::BackupFailed->value)
        ->where('database_backup_id', $backup->id)
        ->exists())->toBeTrue();
});

test('leaves a backup that is still running alone', function (): void {
    $backup = makeDatabaseBackup([
        'status' => BackupStatus::Processing->value,
        'started_at' => now()->subMinutes(5),
        'completed_at' => null,
    ]);

    $this->artisan('backups:sweep')->assertSuccessful();

    expect($backup->refresh()->status)->toBe(BackupStatus::Processing);
});

test('leaves completed, queued and failed backups alone', function (): void {
    $completed = makeDatabaseBackup();
    $pending = makeDatabaseBackup([
        'status' => BackupStatus::Pending->value,
        'started_at' => null,
        'completed_at' => null,
    ]);
    $failed = makeDatabaseBackup([
        'status' => BackupStatus::Failed->value,
        'started_at' => now()->subDay(),
    ]);

    $this->artisan('backups:sweep')->assertSuccessful();

    expect($completed->refresh()->status)->toBe(BackupStatus::Completed)
        ->and($pending->refresh()->status)->toBe(BackupStatus::Pending)
        ->and($failed->refresh()->status)->toBe(BackupStatus::Failed);
});

test('reports orphans without changing them on a dry run', function (): void {
    $backup = makeDatabaseBackup([
        'status' => BackupStatus::Processing->value,
        'started_at' => now()->subHours(3),
    ]);

    $this->artisan('backups:sweep', ['--dry-run' => true])
        ->expectsOutputToContain('would fail')
        ->assertSuccessful();

    expect($backup->refresh()->status)->toBe(BackupStatus::Processing);
});

test('honours an explicit age threshold', function (): void {
    $backup = makeDatabaseBackup([
        'status' => BackupStatus::Processing->value,
        'started_at' => now()->subMinutes(30),
    ]);

    $this->artisan('backups:sweep', ['--minutes' => 10])->assertSuccessful();

    expect($backup->refresh()->status)->toBe(BackupStatus::Failed);
});
