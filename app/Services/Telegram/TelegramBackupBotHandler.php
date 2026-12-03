<?php

namespace App\Services\Telegram;

use App\Enums\BackupStatus;
use App\Enums\BackupType;
use App\Enums\DatabaseBackupAction;
use App\Jobs\CreateDatabaseBackupJob;
use App\Models\DatabaseBackup;
use App\Models\DatabaseBackupSchedule;
use App\Services\DatabaseBackup\BackupException;
use App\Services\DatabaseBackup\TelegramBackupStorageService;
use App\Services\DatabaseBackupAuditService;
use App\Services\DatabaseBackupScheduleService;
use App\Services\DatabaseBackupService;
use Illuminate\Support\Facades\Log;

/**
 * Handles interactive Telegram bot commands and inline keyboard callbacks
 * for triggering daily, weekly, monthly, yearly, or manual database backups
 * and inspecting backup status / schedules.
 */
class TelegramBackupBotHandler
{
    public function __construct(
        protected TelegramBotClient $telegram,
        protected DatabaseBackupService $backups,
        protected DatabaseBackupScheduleService $schedules,
        protected DatabaseBackupAuditService $audit,
    ) {}

    /**
     * Slash-command definitions registered with Telegram's setMyCommands API.
     *
     * @return list<array{command: string, description: string}>
     */
    public static function commandDefinitions(): array
    {
        return [
            ['command' => 'menu', 'description' => 'Open backup control buttons'],
            ['command' => 'backup_daily', 'description' => 'Run a daily database backup now'],
            ['command' => 'backup_weekly', 'description' => 'Run a weekly database backup now'],
            ['command' => 'backup_monthly', 'description' => 'Run a monthly database backup now'],
            ['command' => 'backup_yearly', 'description' => 'Run a yearly database backup now'],
            ['command' => 'backup_manual', 'description' => 'Run a manual database backup now'],
            ['command' => 'status', 'description' => 'Show backup health and storage stats'],
            ['command' => 'list', 'description' => 'List the 10 latest completed backups'],
            ['command' => 'schedules', 'description' => 'Show automated backup schedules'],
            ['command' => 'help', 'description' => 'Show available bot commands'],
        ];
    }

    /**
     * Dispatch a Telegram webhook or getUpdates payload.
     *
     * @param  array<string, mixed>  $update
     */
    public function handleUpdate(array $update): void
    {
        if (isset($update['callback_query']) && is_array($update['callback_query'])) {
            $this->handleCallbackQuery($update['callback_query']);

            return;
        }

        if (isset($update['message']) && is_array($update['message'])) {
            $this->handleMessage($update['message']);
        }
    }

    /**
     * Verify that the Telegram user (and optional chat) are on the allowlist.
     */
    public function isAuthorized(?string $userId, ?string $chatId): bool
    {
        $allowedUsers = $this->normalizedList(config('database-backup.telegram.allowed_user_ids', []));

        if ($allowedUsers === [] || $userId === null || ! in_array($userId, $allowedUsers, true)) {
            return false;
        }

        $allowedChats = $this->normalizedList(config('database-backup.telegram.allowed_chat_ids', []));

        if ($allowedChats !== [] && ($chatId === null || ! in_array($chatId, $allowedChats, true))) {
            return false;
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $message
     */
    private function handleMessage(array $message): void
    {
        $text = trim((string) ($message['text'] ?? ''));

        if ($text === '' || ! str_starts_with($text, '/')) {
            return;
        }

        $chatId = isset($message['chat']['id']) ? (string) $message['chat']['id'] : null;
        $userId = isset($message['from']['id']) ? (string) $message['from']['id'] : null;
        $username = is_string($message['from']['username'] ?? null) ? $message['from']['username'] : null;

        if ($chatId === null) {
            return;
        }

        if (! $this->isAuthorized($userId, $chatId)) {
            $this->rejectUnauthorized($chatId, $userId, $username, $text);

            return;
        }

        [$command, $argument] = $this->parseCommand($text);

        match ($command) {
            '/start', '/menu', '/help' => $this->sendMenu($chatId),
            '/backup' => $this->handleBackupArgument($chatId, $userId, $username, $argument),
            '/backup_daily' => $this->triggerBackup($chatId, $userId, $username, BackupType::Daily, '/backup_daily'),
            '/backup_weekly' => $this->triggerBackup($chatId, $userId, $username, BackupType::Weekly, '/backup_weekly'),
            '/backup_monthly' => $this->triggerBackup($chatId, $userId, $username, BackupType::Monthly, '/backup_monthly'),
            '/backup_yearly' => $this->triggerBackup($chatId, $userId, $username, BackupType::Yearly, '/backup_yearly'),
            '/backup_manual' => $this->triggerBackup($chatId, $userId, $username, BackupType::Manual, '/backup_manual'),
            '/status' => $this->sendStatus($chatId),
            '/list' => $this->sendRecentBackups($chatId),
            '/schedules' => $this->sendSchedules($chatId),
            default => $this->sendUnknownCommand($chatId),
        };
    }

    /**
     * @param  array<string, mixed>  $callbackQuery
     */
    private function handleCallbackQuery(array $callbackQuery): void
    {
        $callbackId = (string) ($callbackQuery['id'] ?? '');
        $data = trim((string) ($callbackQuery['data'] ?? ''));
        $userId = isset($callbackQuery['from']['id']) ? (string) $callbackQuery['from']['id'] : null;
        $username = is_string($callbackQuery['from']['username'] ?? null) ? $callbackQuery['from']['username'] : null;
        $chatId = isset($callbackQuery['message']['chat']['id'])
            ? (string) $callbackQuery['message']['chat']['id']
            : null;

        if ($chatId === null) {
            return;
        }

        if (! $this->isAuthorized($userId, $chatId)) {
            if ($callbackId !== '') {
                $this->telegram->answerCallbackQuery($callbackId, 'Unauthorized Telegram user.', true);
            }

            $this->rejectUnauthorized($chatId, $userId, $username, "callback:{$data}");

            return;
        }

        if ($callbackId !== '') {
            $this->telegram->answerCallbackQuery($callbackId);
        }

        match ($data) {
            'backup:daily' => $this->triggerBackup($chatId, $userId, $username, BackupType::Daily, 'button:daily'),
            'backup:weekly' => $this->triggerBackup($chatId, $userId, $username, BackupType::Weekly, 'button:weekly'),
            'backup:monthly' => $this->triggerBackup($chatId, $userId, $username, BackupType::Monthly, 'button:monthly'),
            'backup:yearly' => $this->triggerBackup($chatId, $userId, $username, BackupType::Yearly, 'button:yearly'),
            'backup:manual' => $this->triggerBackup($chatId, $userId, $username, BackupType::Manual, 'button:manual'),
            'action:status' => $this->sendStatus($chatId),
            'action:list' => $this->sendRecentBackups($chatId),
            'action:schedules' => $this->sendSchedules($chatId),
            'action:menu' => $this->sendMenu($chatId),
            default => $this->sendUnknownCommand($chatId),
        };
    }

    private function handleBackupArgument(
        string $chatId,
        ?string $userId,
        ?string $username,
        ?string $argument,
    ): void {
        if ($argument === null || $argument === '') {
            $this->sendMenu($chatId);

            return;
        }

        $type = BackupType::tryFrom(strtolower($argument));

        if ($type === null || $type === BackupType::Uploaded) {
            $this->telegram->sendMessage(
                $chatId,
                '⚠️ Unsupported backup type. Use: <code>/backup daily</code>, <code>weekly</code>, <code>monthly</code>, <code>yearly</code>, or <code>manual</code>.',
                ['reply_markup' => $this->menuKeyboard()],
            );

            return;
        }

        $this->triggerBackup($chatId, $userId, $username, $type, "/backup {$type->value}");
    }

    private function triggerBackup(
        string $chatId,
        ?string $userId,
        ?string $username,
        BackupType $type,
        string $command,
    ): void {
        try {
            $backup = $this->backups->createRecord(
                type: $type,
                userId: null,
                metadata: array_filter([
                    'source' => 'telegram_bot',
                    'telegram_command' => $command,
                    'telegram_requested_by' => $userId,
                    'telegram_requested_username' => $username,
                    'telegram_reply_chat_id' => $chatId,
                ], static fn (mixed $value): bool => $value !== null && $value !== ''),
            );

            CreateDatabaseBackupJob::dispatch($backup->id);

            $this->audit->record(
                action: DatabaseBackupAction::TelegramCommandTriggered,
                backup: $backup,
                metadata: [
                    'command' => $command,
                    'backup_type' => $type->value,
                    'telegram_user_id' => $userId,
                    'telegram_username' => $username,
                    'telegram_chat_id' => $chatId,
                ],
            );
        } catch (BackupException $exception) {
            $this->telegram->sendMessage(
                $chatId,
                '❌ Could not queue backup: '.TelegramBotClient::escapeHtml($this->backups->sanitize($exception->getMessage())),
            );

            return;
        }

        $typeLabel = strtoupper($type->value);
        $text = implode("\n", [
            "⏳ <b>Queued {$typeLabel} Database Backup</b>",
            '• <b>File:</b> <code>'.TelegramBotClient::escapeHtml($backup->filename).'</code>',
            '• <b>Database:</b> <code>'.TelegramBotClient::escapeHtml($backup->database_name).'</code> ('.TelegramBotClient::escapeHtml($backup->database_driver).')',
            '• <b>Operation UUID:</b> <code>'.TelegramBotClient::escapeHtml($backup->uuid).'</code>',
            '',
            'The compressed <code>.sql.gz</code> archive will be uploaded to your Telegram backup storage automatically once complete.',
        ]);

        $this->telegram->sendMessage($chatId, $text);
    }

    private function sendMenu(string $chatId): void
    {
        $text = implode("\n", [
            '🗄 <b>CourtFlex Database Backup Bot</b>',
            '',
            'Choose a backup type to run immediately, or use slash commands:',
            '• <code>/backup_daily</code> — Daily snapshot',
            '• <code>/backup_weekly</code> — Weekly snapshot',
            '• <code>/backup_monthly</code> — Monthly snapshot',
            '• <code>/backup_yearly</code> — Yearly snapshot',
            '• <code>/backup_manual</code> — Ad-hoc manual snapshot',
            '• <code>/status</code> | <code>/list</code> | <code>/schedules</code>',
        ]);

        $this->telegram->sendMessage($chatId, $text, [
            'reply_markup' => $this->menuKeyboard(),
        ]);
    }

    private function sendStatus(string $chatId): void
    {
        $timezone = (string) config('database-backup.timezone', 'Asia/Manila');
        $completedCount = DatabaseBackup::query()->completed()->count();
        $failedCount = DatabaseBackup::query()->where('status', BackupStatus::Failed->value)->count();
        $localBytes = (int) DatabaseBackup::query()->completed()->sum('file_size');
        $latest = DatabaseBackup::query()->completed()->latest('completed_at')->first();
        $nextRun = $this->schedules->nextScheduledBackup();

        $latestLine = $latest instanceof DatabaseBackup
            ? sprintf(
                '%s (%s, %s, %s)',
                strtoupper($latest->backup_type->value),
                TelegramBackupStorageService::formatBytes((int) $latest->file_size),
                ($latest->completed_at ?? $latest->created_at)?->setTimezone($timezone)->format('Y-m-d H:i T') ?? 'n/a',
                data_get($latest->metadata, 'telegram.status') === 'uploaded' ? 'Archived' : 'Local'
            )
            : 'None yet';

        $nextLine = $nextRun !== null
            ? $nextRun->setTimezone($timezone)->format('Y-m-d H:i T')
            : 'No active schedule';

        $text = implode("\n", [
            '📊 <b>CourtFlex Backup Status</b>',
            '• <b>Completed Backups:</b> '.$completedCount,
            '• <b>Failed Backups:</b> '.$failedCount,
            '• <b>Local Disk Usage:</b> '.TelegramBackupStorageService::formatBytes($localBytes),
            '• <b>Latest Backup:</b> '.TelegramBotClient::escapeHtml($latestLine),
            '• <b>Next Scheduled Run:</b> '.TelegramBotClient::escapeHtml($nextLine),
        ]);

        $this->telegram->sendMessage($chatId, $text, [
            'reply_markup' => $this->menuKeyboard(),
        ]);
    }

    private function sendRecentBackups(string $chatId): void
    {
        $timezone = (string) config('database-backup.timezone', 'Asia/Manila');
        $backups = DatabaseBackup::query()
            ->completed()
            ->latest('id')
            ->limit(10)
            ->get();

        if ($backups->isEmpty()) {
            $this->telegram->sendMessage($chatId, '📋 No completed database backups recorded yet.', [
                'reply_markup' => $this->menuKeyboard(),
            ]);

            return;
        }

        $lines = ['📋 <b>Latest Completed Backups</b>', ''];

        foreach ($backups as $backup) {
            $when = ($backup->completed_at ?? $backup->created_at)
                ?->setTimezone($timezone)
                ->format('Y-m-d H:i');
            $tgStatus = data_get($backup->metadata, 'telegram.status') === 'uploaded' ? '☁️' : '💾';

            $lines[] = sprintf(
                '%s <b>[%s]</b> %s — %s (%s)',
                $tgStatus,
                strtoupper($backup->backup_type->value),
                TelegramBotClient::escapeHtml((string) $when),
                TelegramBackupStorageService::formatBytes((int) $backup->file_size),
                TelegramBotClient::escapeHtml(substr($backup->uuid, 0, 8)),
            );
        }

        $this->telegram->sendMessage($chatId, implode("\n", $lines), [
            'reply_markup' => $this->menuKeyboard(),
        ]);
    }

    private function sendSchedules(string $chatId): void
    {
        $schedules = $this->schedules->ensureDefaults();
        $lines = ['⏰ <b>Automated Backup Schedules</b>', ''];

        foreach ($schedules as $schedule) {
            /** @var DatabaseBackupSchedule $schedule */
            $state = $schedule->is_enabled ? '✅' : '⏸️';
            $next = $schedule->next_run_at !== null
                ? $schedule->next_run_at->setTimezone($schedule->timezone)->format('Y-m-d H:i T')
                : 'Disabled';

            $lines[] = sprintf(
                '%s <b>%s</b> — %s %s (keep %d) | Next: %s',
                $state,
                strtoupper($schedule->frequency->value),
                TelegramBotClient::escapeHtml($schedule->execution_time),
                TelegramBotClient::escapeHtml($schedule->timezone),
                (int) $schedule->retention_count,
                TelegramBotClient::escapeHtml($next),
            );
        }

        $this->telegram->sendMessage($chatId, implode("\n", $lines), [
            'reply_markup' => $this->menuKeyboard(),
        ]);
    }

    private function sendUnknownCommand(string $chatId): void
    {
        $this->telegram->sendMessage(
            $chatId,
            '❓ Unknown command. Send <code>/menu</code> or tap a button below.',
            ['reply_markup' => $this->menuKeyboard()],
        );
    }

    private function rejectUnauthorized(string $chatId, ?string $userId, ?string $username, string $command): void
    {
        Log::warning('Unauthorized Telegram backup bot command rejected.', [
            'telegram_user_id' => $userId,
            'telegram_username' => $username,
            'telegram_chat_id' => $chatId,
            'command' => mb_substr($command, 0, 100),
        ]);

        $this->telegram->sendMessage(
            $chatId,
            '⛔ Unauthorized. Your Telegram user ID is not allowlisted for CourtFlex database backups.'
        );
    }

    /**
     * @return array{inline_keyboard: list<list<array{text: string, callback_data: string}>>}
     */
    private function menuKeyboard(): array
    {
        return [
            'inline_keyboard' => [
                [
                    ['text' => '🗓 Daily Backup', 'callback_data' => 'backup:daily'],
                    ['text' => '📆 Weekly Backup', 'callback_data' => 'backup:weekly'],
                ],
                [
                    ['text' => '📅 Monthly Backup', 'callback_data' => 'backup:monthly'],
                    ['text' => '🎉 Yearly Backup', 'callback_data' => 'backup:yearly'],
                ],
                [
                    ['text' => '⚡ Manual Backup', 'callback_data' => 'backup:manual'],
                ],
                [
                    ['text' => '📊 Status', 'callback_data' => 'action:status'],
                    ['text' => '📋 Recent', 'callback_data' => 'action:list'],
                    ['text' => '⏰ Schedules', 'callback_data' => 'action:schedules'],
                ],
            ],
        ];
    }

    /**
     * Split "/backup_daily@MyBot arg" into ['/backup_daily', 'arg'].
     *
     * @return array{0: string, 1: string|null}
     */
    private function parseCommand(string $text): array
    {
        $parts = preg_split('/\s+/', trim($text), 2) ?: [];
        $rawCommand = strtolower((string) ($parts[0] ?? ''));
        $command = explode('@', $rawCommand, 2)[0];
        $argument = isset($parts[1]) ? trim($parts[1]) : null;

        return [$command, $argument !== '' ? $argument : null];
    }

    /**
     * @return list<string>
     */
    private function normalizedList(mixed $value): array
    {
        if (is_string($value)) {
            $value = explode(',', $value);
        }

        if (! is_array($value)) {
            return [];
        }

        return array_values(array_filter(
            array_map(static fn (mixed $item): string => trim((string) $item), $value),
            static fn (string $item): bool => $item !== ''
        ));
    }
}
