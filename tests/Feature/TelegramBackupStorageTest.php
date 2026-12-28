<?php

use App\Enums\BackupStatus;
use App\Enums\BackupType;
use App\Enums\DatabaseBackupAction;
use App\Jobs\UploadDatabaseBackupToTelegramJob;
use App\Models\DatabaseBackup;
use App\Models\DatabaseBackupAuditLog;
use App\Services\DatabaseBackup\BackupDriverFactory;
use App\Services\DatabaseBackup\Contracts\DatabaseDumpDriver;
use App\Services\DatabaseBackup\DatabaseTarget;
use App\Services\DatabaseBackup\ProcessResult;
use App\Services\DatabaseBackup\ProcessRunner;
use App\Services\DatabaseBackup\TelegramBackupStorageService;
use App\Services\DatabaseBackupRetentionService;
use App\Services\DatabaseBackupService;
use App\Services\DatabaseBackupStorageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Storage::fake('local');

    config([
        'database-backup.disk' => 'local',
        'database-backup.path' => 'database-backups',
        'database-backup.temporary_path' => 'database-backups-tmp-test',
        'database-backup.telegram.enabled' => true,
        'database-backup.telegram.bot_token' => '123456:TEST_BOT_TOKEN',
        'database-backup.telegram.chat_id' => '-100999888777',
        'database-backup.telegram.topic_ids' => [
            'manual' => null,
            'daily' => null,
            'weekly' => null,
            'monthly' => null,
            'yearly' => null,
        ],
        'database-backup.telegram.auto_upload' => true,
        'database-backup.telegram.notify_on_failure' => true,
        'database-backup.telegram.max_part_bytes' => 45 * 1024 * 1024,
        'database-backup.telegram.compression_level' => 6,
    ]);
});

function createStoredCompletedBackup(
    BackupType $type = BackupType::Daily,
    string $sqlContent = "-- MySQL dump\nCREATE TABLE test (id INT);\nINSERT INTO test VALUES (1);\n",
    array $metadata = [],
): DatabaseBackup {
    $storage = app(DatabaseBackupStorageService::class);
    $filename = "database_backup_mysql_{$type->value}_2026-12-03_02-00-00.sql";
    $path = $storage->relativePath($filename);

    Storage::disk('local')->put($path, $sqlContent);

    return DatabaseBackup::create([
        'filename' => $filename,
        'database_driver' => 'mysql',
        'database_name' => 'courtflex',
        'backup_type' => $type,
        'storage_disk' => 'local',
        'storage_path' => $path,
        'file_size' => strlen($sqlContent),
        'checksum_sha256' => hash('sha256', $sqlContent),
        'status' => BackupStatus::Completed,
        'started_at' => now()->subSeconds(5),
        'completed_at' => now(),
        'duration_seconds' => 5,
        'metadata' => $metadata,
    ]);
}

test('uploads a gzipped backup archive to Telegram, records metadata and audit log, and cleans temporary files', function (): void {
    Http::fake([
        'https://api.telegram.org/bot123456:TEST_BOT_TOKEN/sendDocument' => Http::response([
            'ok' => true,
            'result' => [
                'message_id' => 4201,
                'document' => [
                    'file_id' => 'BQACAgIAAxkBAAIB',
                    'file_unique_id' => 'AgADUnique01',
                ],
            ],
        ]),
    ]);

    $backup = createStoredCompletedBackup(BackupType::Daily);
    $result = app(TelegramBackupStorageService::class)->upload($backup);

    $backup->refresh();

    expect($result['status'])->toBe('uploaded')
        ->and($result['parts_count'])->toBe(1)
        ->and($result['chat_id'])->toBe('-100999888777')
        ->and($result['parts'][0]['message_id'])->toBe(4201)
        ->and($result['parts'][0]['file_id'])->toBe('BQACAgIAAxkBAAIB')
        ->and(data_get($backup->metadata, 'telegram.status'))->toBe('uploaded')
        ->and(data_get($backup->metadata, 'telegram.archive_filename'))->toBe($backup->filename.'.gz');

    Http::assertSent(function (HttpRequest $request): bool {
        if (! str_contains($request->url(), '/sendDocument')) {
            return false;
        }

        $parts = collect($request->data());
        $document = $parts->firstWhere('name', 'document');
        $caption = $parts->firstWhere('name', 'caption');

        return ($document['filename'] ?? null) === 'database_backup_mysql_daily_2026-12-03_02-00-00.sql.gz'
            && str_contains((string) ($caption['contents'] ?? ''), 'CourtFlex DAILY Backup');
    });

    expect(DatabaseBackupAuditLog::query()
        ->where('action', DatabaseBackupAction::TelegramUploaded->value)
        ->where('database_backup_id', $backup->id)
        ->exists())->toBeTrue();

    $tempGlob = glob(storage_path('app/database-backups-tmp-test/tg_'.$backup->id.'_*')) ?: [];
    expect($tempGlob)->toBeEmpty();
});

test('splits compressed archives exceeding max_part_bytes into numbered parts', function (): void {
    config(['database-backup.telegram.max_part_bytes' => 1024]);

    $sequence = 1;
    Http::fake([
        'https://api.telegram.org/bot123456:TEST_BOT_TOKEN/sendDocument' => function () use (&$sequence) {
            $id = 5000 + $sequence;
            $part = $sequence++;

            return Http::response([
                'ok' => true,
                'result' => [
                    'message_id' => $id,
                    'document' => [
                        'file_id' => "FILE_PART_{$part}",
                        'file_unique_id' => "UNIQUE_PART_{$part}",
                    ],
                ],
            ]);
        },
    ]);

    // Incompressible random hex payload forces gzip size above 2 KB so at least 2 parts are uploaded.
    $payload = '-- MySQL dump'."\n".bin2hex(random_bytes(3500));
    $backup = createStoredCompletedBackup(BackupType::Yearly, $payload);

    $result = app(TelegramBackupStorageService::class)->upload($backup);

    expect($result['parts_count'])->toBeGreaterThanOrEqual(2)
        ->and($result['parts'][0]['filename'])->toEndWith('.sql.gz.part001')
        ->and($result['parts'][1]['filename'])->toEndWith('.sql.gz.part002');

    Http::assertSentCount($result['parts_count']);
});

test('routes backup archives to the configured Telegram forum topic ID and notifies requesting chat when different', function (): void {
    config(['database-backup.telegram.topic_ids.weekly' => '77']);

    Http::fake([
        'https://api.telegram.org/bot123456:TEST_BOT_TOKEN/sendDocument' => Http::response([
            'ok' => true,
            'result' => [
                'message_id' => 9001,
                'document' => ['file_id' => 'F9001', 'file_unique_id' => 'U9001'],
            ],
        ]),
        'https://api.telegram.org/bot123456:TEST_BOT_TOKEN/sendMessage' => Http::response([
            'ok' => true,
            'result' => ['message_id' => 9002],
        ]),
    ]);

    $backup = createStoredCompletedBackup(
        type: BackupType::Weekly,
        metadata: ['telegram_reply_chat_id' => '555111222'],
    );

    $result = app(TelegramBackupStorageService::class)->upload($backup);

    expect($result['topic_id'])->toBe(77);

    Http::assertSent(function (HttpRequest $request): bool {
        if (! str_contains($request->url(), '/sendDocument')) {
            return false;
        }

        $topic = collect($request->data())->firstWhere('name', 'message_thread_id');

        return (string) ($topic['contents'] ?? '') === '77';
    });

    Http::assertSent(fn (HttpRequest $request): bool => str_contains($request->url(), '/sendMessage')
        && $request['chat_id'] === '555111222'
        && str_contains((string) $request['text'], 'Archived to Telegram'));
});

test('dispatches UploadDatabaseBackupToTelegramJob automatically when a backup run completes', function (): void {
    Queue::fake();

    $driver = Mockery::mock(DatabaseDumpDriver::class);
    $driver->shouldReceive('verify')->once();
    $driver->shouldReceive('dumpCommand')->once()->andReturn(['fake-dump']);
    $driver->shouldReceive('environment')->once()->andReturn([]);
    $driver->shouldReceive('dumpWritesToStdout')->once()->andReturn(false);

    $factory = Mockery::mock(BackupDriverFactory::class);
    $factory->shouldReceive('forDriver')->once()->andReturn($driver);

    $runner = Mockery::mock(ProcessRunner::class);
    $runner->shouldReceive('run')->once()->andReturn(new ProcessResult(exitCode: 0, output: '', errorOutput: ''));

    $this->app->instance(BackupDriverFactory::class, $factory);
    $this->app->instance(ProcessRunner::class, $runner);

    $target = DatabaseTarget::fromConnection();
    $storage = app(DatabaseBackupStorageService::class);
    $filename = 'database_backup_test_auto_upload.sql';
    $relativePath = $storage->relativePath($filename);
    file_put_contents($storage->stagingPath($filename), "-- dump\nCREATE TABLE demo (id integer);\n-- Dump completed\nCOMMIT;\n");

    $backup = DatabaseBackup::create([
        'filename' => $filename,
        'database_driver' => $target->engine,
        'database_name' => $target->database,
        'backup_type' => BackupType::Monthly,
        'storage_disk' => 'local',
        'storage_path' => $relativePath,
        'status' => BackupStatus::Pending,
    ]);

    app(DatabaseBackupService::class)->run($backup);

    Queue::assertPushed(
        UploadDatabaseBackupToTelegramJob::class,
        fn (UploadDatabaseBackupToTelegramJob $job): bool => $job->backupId === $backup->id
    );
});

test('does not dispatch Telegram upload job when Telegram backup storage is disabled', function (): void {
    Queue::fake();
    config(['database-backup.telegram.enabled' => false]);

    $driver = Mockery::mock(DatabaseDumpDriver::class);
    $driver->shouldReceive('verify')->once();
    $driver->shouldReceive('dumpCommand')->once()->andReturn(['fake-dump']);
    $driver->shouldReceive('environment')->once()->andReturn([]);
    $driver->shouldReceive('dumpWritesToStdout')->once()->andReturn(false);

    $factory = Mockery::mock(BackupDriverFactory::class);
    $factory->shouldReceive('forDriver')->once()->andReturn($driver);

    $runner = Mockery::mock(ProcessRunner::class);
    $runner->shouldReceive('run')->once()->andReturn(new ProcessResult(exitCode: 0, output: '', errorOutput: ''));

    $this->app->instance(BackupDriverFactory::class, $factory);
    $this->app->instance(ProcessRunner::class, $runner);

    $target = DatabaseTarget::fromConnection();
    $storage = app(DatabaseBackupStorageService::class);
    $filename = 'database_backup_test_disabled.sql';
    $relativePath = $storage->relativePath($filename);
    file_put_contents($storage->stagingPath($filename), "-- dump\nCREATE TABLE demo (id integer);\n-- Dump completed\nCOMMIT;\n");

    $backup = DatabaseBackup::create([
        'filename' => $filename,
        'database_driver' => $target->engine,
        'database_name' => $target->database,
        'backup_type' => BackupType::Daily,
        'storage_disk' => 'local',
        'storage_path' => $relativePath,
        'status' => BackupStatus::Pending,
    ]);

    app(DatabaseBackupService::class)->run($backup);

    Queue::assertNotPushed(UploadDatabaseBackupToTelegramJob::class);
});

test('local retention cleanup removes local files while preserving Telegram archive metadata', function (): void {
    Http::fake();
    config(['database-backup.schedules.daily.retention' => 1]);

    $older = createStoredCompletedBackup(
        type: BackupType::Daily,
        metadata: [
            'telegram' => [
                'status' => 'uploaded',
                'chat_id' => '-100999888777',
                'parts_count' => 1,
                'parts' => [['part' => 1, 'message_id' => 101, 'file_id' => 'KEEP_IN_TG']],
            ],
        ],
    );
    $older->forceFill(['created_at' => now()->subDays(2), 'completed_at' => now()->subDays(2)])->save();

    $newer = createStoredCompletedBackup(type: BackupType::Daily);
    $newer->forceFill(['filename' => 'database_backup_mysql_daily_2026-12-03_02-01-00.sql'])->save();

    $summary = app(DatabaseBackupRetentionService::class)->cleanup();

    $older->refresh();

    expect($summary['deleted'])->toBe(1)
        ->and($older->status)->toBe(BackupStatus::Deleted)
        ->and(data_get($older->metadata, 'telegram.parts.0.file_id'))->toBe('KEEP_IN_TG');

    // Never calls deleteMessage on Telegram — Telegram stays a permanent off-site archive.
    Http::assertNothingSent();
});
