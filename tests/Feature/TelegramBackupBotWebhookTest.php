<?php

use App\Enums\BackupStatus;
use App\Enums\BackupType;
use App\Enums\DatabaseBackupAction;
use App\Jobs\CreateDatabaseBackupJob;
use App\Models\DatabaseBackup;
use App\Models\DatabaseBackupAuditLog;
use App\Services\DatabaseBackupStorageService;
use Database\Seeders\PlatformAdminSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->seed(PlatformAdminSeeder::class);

    Storage::fake('local');

    // Keep RefreshDatabase on fast in-memory PDO while exposing a file path to DatabaseTarget::fromConnection().
    config([
        'app.url' => 'https://api.courtflex.test',
        'database.connections.sqlite.database' => storage_path('app/testing-telegram-backup.sqlite'),
        'database-backup.disk' => 'local',
        'database-backup.path' => 'database-backups',
        'database-backup.temporary_path' => 'database-backups-tmp-test',
        'database-backup.telegram.enabled' => true,
        'database-backup.telegram.bot_token' => '987654:BOT_SECRET_TOKEN',
        'database-backup.telegram.chat_id' => '-1001234567890',
        'database-backup.telegram.allowed_user_ids' => ['111222333'],
        'database-backup.telegram.allowed_chat_ids' => [],
        'database-backup.telegram.webhook_secret' => 'super-secret-webhook-token',
    ]);
});

function telegramMessageUpdate(string $text, int $userId = 111222333, int $chatId = 111222333): array
{
    return [
        'update_id' => 1001,
        'message' => [
            'message_id' => 55,
            'from' => [
                'id' => $userId,
                'is_bot' => false,
                'username' => 'ops_admin',
            ],
            'chat' => [
                'id' => $chatId,
                'type' => 'private',
            ],
            'text' => $text,
        ],
    ];
}

test('webhook returns 404 when Telegram backup bot is disabled', function (): void {
    config(['database-backup.telegram.enabled' => false]);

    $this->postJson('/api/v1/webhooks/telegram/backup-bot', telegramMessageUpdate('/menu'), [
        'X-Telegram-Bot-Api-Secret-Token' => 'super-secret-webhook-token',
    ])->assertNotFound();
});

test('webhook rejects missing or mismatched secret token with 403', function (): void {
    $this->postJson('/api/v1/webhooks/telegram/backup-bot', telegramMessageUpdate('/menu'))
        ->assertForbidden();

    $this->postJson('/api/v1/webhooks/telegram/backup-bot', telegramMessageUpdate('/menu'), [
        'X-Telegram-Bot-Api-Secret-Token' => 'wrong-secret',
    ])->assertForbidden();
});

test('rejects unauthorized Telegram user IDs without queueing any backup', function (): void {
    Queue::fake();
    Http::fake([
        'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]]),
    ]);

    $this->postJson('/api/v1/webhooks/telegram/backup-bot', telegramMessageUpdate('/backup_daily', userId: 999888777, chatId: 999888777), [
        'X-Telegram-Bot-Api-Secret-Token' => 'super-secret-webhook-token',
    ])->assertOk();

    Queue::assertNotPushed(CreateDatabaseBackupJob::class);
    $this->assertDatabaseCount('database_backups', 0);

    Http::assertSent(fn (HttpRequest $request): bool => str_contains($request->url(), '/sendMessage')
        && $request['chat_id'] === '999888777'
        && str_contains((string) $request['text'], 'Unauthorized'));
});

test('allows authorized admins to manually trigger daily, weekly, monthly, yearly, and manual backups via slash commands', function (string $command, BackupType $expectedType): void {
    Queue::fake();
    Http::fake([
        'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 10]]),
    ]);

    $this->postJson('/api/v1/webhooks/telegram/backup-bot', telegramMessageUpdate($command), [
        'X-Telegram-Bot-Api-Secret-Token' => 'super-secret-webhook-token',
    ])->assertOk()->assertJson(['ok' => true]);

    $backup = DatabaseBackup::query()->latest('id')->first();

    expect($backup)->not->toBeNull()
        ->and($backup->backup_type)->toBe($expectedType)
        ->and($backup->status)->toBe(BackupStatus::Pending)
        ->and(data_get($backup->metadata, 'source'))->toBe('telegram_bot')
        ->and(data_get($backup->metadata, 'telegram_requested_by'))->toBe('111222333')
        ->and(data_get($backup->metadata, 'telegram_reply_chat_id'))->toBe('111222333');

    Queue::assertPushed(
        CreateDatabaseBackupJob::class,
        fn (CreateDatabaseBackupJob $job): bool => $job->backupId === $backup->id
    );

    expect(DatabaseBackupAuditLog::query()
        ->where('action', DatabaseBackupAction::TelegramCommandTriggered->value)
        ->where('database_backup_id', $backup->id)
        ->exists())->toBeTrue();
})->with([
    'daily command' => ['/backup_daily', BackupType::Daily],
    'weekly command' => ['/backup_weekly', BackupType::Weekly],
    'monthly command' => ['/backup_monthly', BackupType::Monthly],
    'yearly command' => ['/backup_yearly', BackupType::Yearly],
    'manual command' => ['/backup_manual', BackupType::Manual],
    'generic backup daily' => ['/backup daily', BackupType::Daily],
    'group mention command' => ['/backup_yearly@CourtFlexBackupBot', BackupType::Yearly],
]);

test('supports inline keyboard callback queries for triggering backups and viewing menu/status/schedules', function (): void {
    Queue::fake();
    Http::fake([
        'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 20]]),
    ]);

    $callbackPayload = [
        'update_id' => 2002,
        'callback_query' => [
            'id' => 'cbq-123',
            'from' => ['id' => 111222333, 'username' => 'ops_admin'],
            'message' => ['message_id' => 12, 'chat' => ['id' => 111222333, 'type' => 'private']],
            'data' => 'backup:monthly',
        ],
    ];

    $this->postJson('/api/v1/webhooks/telegram/backup-bot', $callbackPayload, [
        'X-Telegram-Bot-Api-Secret-Token' => 'super-secret-webhook-token',
    ])->assertOk();

    $backup = DatabaseBackup::query()->latest('id')->first();
    expect($backup?->backup_type)->toBe(BackupType::Monthly);

    Queue::assertPushed(CreateDatabaseBackupJob::class);

    Http::assertSent(fn (HttpRequest $request): bool => str_contains($request->url(), '/answerCallbackQuery')
        && $request['callback_query_id'] === 'cbq-123');

    foreach (['/menu', '/status', '/list', '/schedules'] as $cmd) {
        $this->postJson('/api/v1/webhooks/telegram/backup-bot', telegramMessageUpdate($cmd), [
            'X-Telegram-Bot-Api-Secret-Token' => 'super-secret-webhook-token',
        ])->assertOk();
    }

    Http::assertSent(fn (HttpRequest $request): bool => str_contains($request->url(), '/sendMessage')
        && str_contains((string) $request['text'], 'Automated Backup Schedules')
        && str_contains((string) $request['text'], 'YEARLY'));
});

test('artisan set-webhook, poll --once, and sync --sync commands work end-to-end', function (): void {
    Queue::fake();
    Http::fake([
        'https://api.telegram.org/bot987654:BOT_SECRET_TOKEN/setWebhook' => Http::response(['ok' => true, 'result' => true]),
        'https://api.telegram.org/bot987654:BOT_SECRET_TOKEN/setMyCommands' => Http::response(['ok' => true, 'result' => true]),
        'https://api.telegram.org/bot987654:BOT_SECRET_TOKEN/getUpdates' => Http::response([
            'ok' => true,
            'result' => [telegramMessageUpdate('/backup_weekly')],
        ]),
        'https://api.telegram.org/bot987654:BOT_SECRET_TOKEN/sendMessage' => Http::response(['ok' => true, 'result' => ['message_id' => 33]]),
        'https://api.telegram.org/bot987654:BOT_SECRET_TOKEN/sendDocument' => Http::response([
            'ok' => true,
            'result' => [
                'message_id' => 44,
                'document' => ['file_id' => 'SYNC_FILE_44', 'file_unique_id' => 'SYNC_UNIQ_44'],
            ],
        ]),
    ]);

    $this->artisan('telegram:backup-bot:set-webhook')
        ->expectsOutputToContain('https://api.courtflex.test/api/v1/webhooks/telegram/backup-bot')
        ->assertSuccessful();

    $this->artisan('telegram:backup-bot:poll', ['--once' => true])
        ->assertSuccessful();

    expect(DatabaseBackup::query()->where('backup_type', BackupType::Weekly->value)->exists())->toBeTrue();

    // Seed a completed backup file and test manual sync upload.
    $storage = app(DatabaseBackupStorageService::class);
    $filename = 'database_backup_mysql_manual_2026-12-03_10-00-00.sql';
    $path = $storage->relativePath($filename);
    Storage::disk('local')->put($path, "-- MySQL dump\nSELECT 1;\n");

    $completed = DatabaseBackup::create([
        'filename' => $filename,
        'database_driver' => 'mysql',
        'database_name' => 'courtflex',
        'backup_type' => BackupType::Manual,
        'storage_disk' => 'local',
        'storage_path' => $path,
        'file_size' => 24,
        'checksum_sha256' => hash('sha256', "-- MySQL dump\nSELECT 1;\n"),
        'status' => BackupStatus::Completed,
        'completed_at' => now(),
    ]);

    $this->artisan('telegram:backup-bot:sync', ['backup' => $completed->uuid, '--sync' => true])
        ->expectsOutputToContain('archived to Telegram')
        ->assertSuccessful();

    $completed->refresh();
    expect(data_get($completed->metadata, 'telegram.parts.0.file_id'))->toBe('SYNC_FILE_44');
});

test('telegram webhook endpoint is excluded from public API documentation', function (): void {
    config(['api-docs.enabled' => true, 'api-docs.cache.enabled' => false]);

    $response = $this->get('/docs-api-endpoints')->assertOk();

    expect($response->getContent())->not->toContain('webhooks/telegram/backup-bot');
});
