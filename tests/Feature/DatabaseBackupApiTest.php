<?php

use App\Jobs\CreateDatabaseBackupJob;
use App\Models\DatabaseBackup;
use App\Models\DatabaseRestoreLog;
use Database\Seeders\PlatformAdminSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    $this->databasePath = useTemporaryFileDatabase();

    $this->artisan('migrate:fresh', ['--force' => true])->assertSuccessful();

    $this->seed(RolesAndPermissionsSeeder::class);
    $this->seed(PlatformAdminSeeder::class);

    Storage::fake('local');
    Queue::fake();
    config(['database-backup.execute_synchronously' => false]);

    $this->admin = databaseBackupAdmin();
});

afterEach(function (): void {
    DB::disconnect('sqlite');

    if (isset($this->databasePath) && is_file($this->databasePath)) {
        @unlink($this->databasePath);
    }
});

test('an administrator can queue a manual backup', function (): void {
    $response = $this->actingAs($this->admin)
        ->postJson('/api/v1/sysadmin/database-backups', ['notes' => 'before upgrade']);

    $response->assertAccepted()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.backup_type', 'manual')
        ->assertJsonPath('data.status', 'pending')
        ->assertJsonStructure(['meta' => ['operation_id']]);

    expect($response->json('meta.operation_id'))->toBeString()->not->toBe('');

    Queue::assertPushed(CreateDatabaseBackupJob::class);

    $this->assertDatabaseHas('database_backups', [
        'backup_type' => 'manual',
        'status' => 'pending',
    ]);
});

test('an administrator manual backup executes immediately when synchronous mode is enabled', function (): void {
    config(['database-backup.execute_synchronously' => true]);

    $response = $this->actingAs($this->admin)
        ->postJson('/api/v1/sysadmin/database-backups', ['notes' => 'immediate backup']);

    $response->assertCreated()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.backup_type', 'manual')
        ->assertJsonPath('data.status', 'completed');

    expect($response->json('data.file_size'))->toBeGreaterThan(0);

    Queue::assertNotPushed(CreateDatabaseBackupJob::class);
});

test('an administrator can upload an external sqlite dump', function (): void {
    $content = "PRAGMA foreign_keys=OFF;\nBEGIN TRANSACTION;\nCREATE TABLE players (id integer primary key, name text);\nCOMMIT;\n";

    $file = UploadedFile::fake()->createWithContent('external-dump.sql', $content);

    $response = $this->actingAs($this->admin)
        ->post('/api/v1/sysadmin/database-backups/upload', ['file' => $file], ['Accept' => 'application/json']);

    $response->assertCreated()
        ->assertJsonPath('data.status', 'completed')
        ->assertJsonPath('data.database_driver', 'sqlite')
        ->assertJsonPath('data.original_filename', 'external-dump.sql');

    $backup = DatabaseBackup::query()->latest('id')->firstOrFail();

    expect($backup->file_size)->toBe(strlen($content));
    expect($backup->checksum_sha256)->toBe(hash('sha256', $content));

    Queue::assertNotPushed(CreateDatabaseBackupJob::class);
    Storage::disk('local')->assertExists($backup->storage_path);
});

test('an upload with a disallowed extension is rejected', function (): void {
    $file = UploadedFile::fake()->createWithContent('dump.txt', 'select 1;');

    $this->actingAs($this->admin)
        ->post('/api/v1/sysadmin/database-backups/upload', ['file' => $file], ['Accept' => 'application/json'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('file');

    $this->assertDatabaseCount('database_backups', 0);
});

test('an unreadable dump is stored with an unknown database driver', function (): void {
    $file = UploadedFile::fake()->createWithContent('mystery.sql', 'select 1;');

    $this->actingAs($this->admin)
        ->post('/api/v1/sysadmin/database-backups/upload', ['file' => $file], ['Accept' => 'application/json'])
        ->assertCreated()
        ->assertJsonPath('data.database_driver', 'unknown');
});

test('a completed backup can be downloaded', function (): void {
    $content = "PRAGMA foreign_keys=OFF;\n-- dump body\n";
    $path = 'database-backups/download.sql';

    Storage::disk('local')->put($path, $content);

    $backup = makeDatabaseBackup([
        'filename' => 'download.sql',
        'storage_path' => $path,
        'file_size' => strlen($content),
        'checksum_sha256' => hash('sha256', $content),
    ]);

    $response = $this->actingAs($this->admin)
        ->get('/api/v1/sysadmin/database-backups/'.$backup->id.'/download');

    $response->assertOk();

    expect($response->headers->get('content-type'))->toContain('application/sql');
    expect($response->headers->get('content-disposition'))->toContain('download.sql');
    expect($response->streamedContent())->toBe($content);
});

test('a pending backup cannot be downloaded', function (): void {
    $backup = makeDatabaseBackup(['status' => 'pending', 'storage_path' => 'database-backups/pending.sql']);

    $this->actingAs($this->admin)
        ->getJson('/api/v1/sysadmin/database-backups/'.$backup->id.'/download')
        ->assertUnprocessable();
});

test('a completed backup download fails when the file is missing', function (): void {
    $backup = makeDatabaseBackup(['storage_path' => 'database-backups/gone.sql']);

    $this->actingAs($this->admin)
        ->getJson('/api/v1/sysadmin/database-backups/'.$backup->id.'/download')
        ->assertNotFound();
});

test('a pending backup cannot be deleted', function (): void {
    $backup = makeDatabaseBackup(['status' => 'processing']);

    $this->actingAs($this->admin)
        ->deleteJson('/api/v1/sysadmin/database-backups/'.$backup->id)
        ->assertUnprocessable();

    expect($backup->fresh()->status->value)->toBe('processing');
});

test('a completed backup can be deleted and its file removed', function (): void {
    $path = 'database-backups/deletable.sql';

    Storage::disk('local')->put($path, "PRAGMA foreign_keys=OFF;\n");

    $backup = makeDatabaseBackup(['storage_path' => $path]);

    $this->actingAs($this->admin)
        ->deleteJson('/api/v1/sysadmin/database-backups/'.$backup->id)
        ->assertOk()
        ->assertJsonPath('success', true);

    expect($backup->fresh()->status->value)->toBe('deleted');
    Storage::disk('local')->assertMissing($path);
});

test('deleted backups leave the history unless they are asked for', function (): void {
    $path = 'database-backups/removed.sql';

    Storage::disk('local')->put($path, "PRAGMA foreign_keys=OFF;\n");

    $removed = makeDatabaseBackup(['storage_path' => $path]);
    $kept = makeDatabaseBackup(['backup_type' => 'daily']);

    $this->actingAs($this->admin)
        ->deleteJson('/api/v1/sysadmin/database-backups/'.$removed->id)
        ->assertOk();

    $this->actingAs($this->admin)
        ->getJson('/api/v1/sysadmin/database-backups')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.id', $kept->id);

    $this->actingAs($this->admin)
        ->getJson('/api/v1/sysadmin/database-backups?status=deleted')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $removed->id);
});

test('the history can be filtered by status and type', function (): void {
    makeDatabaseBackup(['backup_type' => 'manual', 'status' => 'completed']);
    makeDatabaseBackup([
        'filename' => 'daily_failed.sql',
        'backup_type' => 'daily',
        'status' => 'failed',
        'error_message' => 'boom',
    ]);

    $this->actingAs($this->admin)
        ->getJson('/api/v1/sysadmin/database-backups?status=failed')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.status', 'failed');

    $this->actingAs($this->admin)
        ->getJson('/api/v1/sysadmin/database-backups?type=daily')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.backup_type', 'daily');
});

test('the monitoring endpoint reports backup and restore health', function (): void {
    makeDatabaseBackup(['status' => 'completed', 'file_size' => 2048]);
    makeDatabaseBackup([
        'filename' => 'daily_failed.sql',
        'backup_type' => 'daily',
        'status' => 'failed',
        'completed_at' => now(),
        'error_message' => 'disk full',
    ]);

    $response = $this->actingAs($this->admin)
        ->getJson('/api/v1/sysadmin/database-backups/monitoring')
        ->assertOk()
        ->assertJsonPath('data.is_enabled', true)
        ->assertJsonPath('data.storage_bytes', 2048)
        ->assertJsonPath('data.latest_failed_backup.error_message', 'disk full');

    $response->assertJsonStructure([
        'data' => [
            'is_enabled',
            'restore_enabled',
            'storage_bytes',
            'backups_by_status',
            'backups_by_type',
            'latest_backup',
            'latest_failed_backup',
            'next_scheduled_backup',
            'active_restore',
            'latest_restore',
        ],
    ]);
});

test('the audit log for a backup can be listed', function (): void {
    $path = 'database-backups/audited.sql';
    Storage::disk('local')->put($path, "PRAGMA foreign_keys=OFF;\n");

    $backup = makeDatabaseBackup(['storage_path' => $path]);

    $this->actingAs($this->admin)
        ->deleteJson('/api/v1/sysadmin/database-backups/'.$backup->id)
        ->assertOk();

    $this->actingAs($this->admin)
        ->getJson('/api/v1/sysadmin/database-backups/audit-logs?backup_id='.$backup->id)
        ->assertOk()
        ->assertJsonPath('data.0.action', 'backup.deleted');
});

test('an administrator can bulk delete completed backups and their files', function (): void {
    $paths = [
        'database-backups/bulk-a.sql',
        'database-backups/bulk-b.sql',
    ];

    foreach ($paths as $path) {
        Storage::disk('local')->put($path, "PRAGMA foreign_keys=OFF;\n");
    }

    $first = makeDatabaseBackup(['storage_path' => $paths[0], 'filename' => 'bulk-a.sql']);
    $second = makeDatabaseBackup(['storage_path' => $paths[1], 'filename' => 'bulk-b.sql']);

    $this->actingAs($this->admin)
        ->postJson('/api/v1/sysadmin/database-backups/bulk-delete', [
            'ids' => [$first->id, $second->id],
            'confirm' => true,
        ])
        ->assertOk()
        ->assertJsonPath('data.deleted', 2)
        ->assertJsonPath('data.failed', []);

    expect($first->fresh()->status->value)->toBe('deleted')
        ->and($second->fresh()->status->value)->toBe('deleted');

    foreach ($paths as $path) {
        Storage::disk('local')->assertMissing($path);
    }
});

test('bulk delete reports per-item failures instead of aborting the batch', function (): void {
    $path = 'database-backups/bulk-keep.sql';
    Storage::disk('local')->put($path, "PRAGMA foreign_keys=OFF;\n");

    $completed = makeDatabaseBackup(['storage_path' => $path, 'filename' => 'bulk-completed.sql']);
    $running = makeDatabaseBackup(['status' => 'processing', 'filename' => 'bulk-running.sql']);

    $response = $this->actingAs($this->admin)
        ->postJson('/api/v1/sysadmin/database-backups/bulk-delete', [
            'ids' => [$completed->id, $running->id, 999999],
            'confirm' => true,
        ])
        ->assertOk()
        ->assertJsonPath('data.deleted', 1);

    $failed = collect($response->json('data.failed'));

    expect($completed->fresh()->status->value)->toBe('deleted')
        ->and($running->fresh()->status->value)->toBe('processing')
        ->and($failed->pluck('id'))->toContain($running->id)
        ->and($failed->pluck('id'))->toContain(999999);

    Storage::disk('local')->assertMissing($path);
});

test('bulk delete without confirmation is rejected', function (): void {
    $backup = makeDatabaseBackup();

    $this->actingAs($this->admin)
        ->postJson('/api/v1/sysadmin/database-backups/bulk-delete', [
            'ids' => [$backup->id],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('confirm');

    expect($backup->fresh()->status->value)->toBe('completed');
});

test('bulk delete with an empty id list is rejected', function (): void {
    $this->actingAs($this->admin)
        ->postJson('/api/v1/sysadmin/database-backups/bulk-delete', [
            'ids' => [],
            'confirm' => true,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('ids');
});

test('a restore log can be deleted without touching the backup snapshot', function (): void {
    $backup = makeDatabaseBackup();
    $log = DatabaseRestoreLog::query()->create([
        'database_backup_id' => $backup->id,
        'original_filename' => $backup->filename,
        'database_driver' => 'sqlite',
        'database_name' => 'testing',
        'restore_status' => 'completed',
        'started_at' => now(),
        'completed_at' => now(),
        'duration_seconds' => 2,
        'executed_by' => $this->admin->id,
    ]);

    $this->actingAs($this->admin)
        ->deleteJson('/api/v1/sysadmin/database-backups/operations/'.$log->id)
        ->assertOk()
        ->assertJsonPath('data.deleted', true);

    expect(DatabaseRestoreLog::query()->find($log->id))->toBeNull()
        ->and(DatabaseBackup::query()->find($backup->id))->not->toBeNull();
});

test('restore logs can be bulk deleted while backups stay in place', function (): void {
    $backup = makeDatabaseBackup();
    $logs = collect(range(1, 3))->map(fn (int $i): DatabaseRestoreLog => DatabaseRestoreLog::query()->create([
        'database_backup_id' => $backup->id,
        'original_filename' => $backup->filename,
        'database_driver' => 'sqlite',
        'database_name' => 'testing',
        'restore_status' => 'completed',
        'started_at' => now(),
        'completed_at' => now(),
        'duration_seconds' => $i,
        'executed_by' => $this->admin->id,
    ]));

    $this->actingAs($this->admin)
        ->postJson('/api/v1/sysadmin/database-backups/operations/bulk-delete', [
            'ids' => $logs->take(2)->pluck('id')->all(),
            'confirm' => true,
        ])
        ->assertOk()
        ->assertJsonPath('data.deleted', 2);

    expect(DatabaseRestoreLog::query()->count())->toBe(1)
        ->and(DatabaseBackup::query()->find($backup->id))->not->toBeNull();
});
