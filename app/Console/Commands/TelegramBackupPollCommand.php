<?php

namespace App\Console\Commands;

use App\Services\Telegram\TelegramBackupBotHandler;
use App\Services\Telegram\TelegramBotClient;
use App\Services\Telegram\TelegramBotException;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('telegram:backup-bot:poll {--timeout=25 : Long-polling timeout in seconds (0-50)} {--once : Process one batch of updates and exit}')]
#[Description('Poll Telegram Bot API updates for local development and testing without a public HTTPS webhook.')]
class TelegramBackupPollCommand extends Command
{
    private bool $shouldStop = false;

    public function handle(TelegramBotClient $telegram, TelegramBackupBotHandler $handler): int
    {
        if (! (bool) config('database-backup.telegram.enabled', false) || ! $telegram->isConfigured()) {
            $this->error('Telegram backup bot is disabled or TELEGRAM_BACKUP_BOT_TOKEN is missing.');

            return self::FAILURE;
        }

        $once = (bool) $this->option('once');
        $timeout = max(0, min(50, (int) $this->option('timeout')));
        $offset = null;

        if (! $once) {
            if (function_exists('pcntl_signal')) {
                pcntl_async_signals(true);
                pcntl_signal(SIGINT, fn (): bool => $this->shouldStop = true);
                pcntl_signal(SIGTERM, fn (): bool => $this->shouldStop = true);
            }

            try {
                $webhookInfo = $telegram->getWebhookInfo();

                if (is_string($webhookInfo['url'] ?? null) && $webhookInfo['url'] !== '') {
                    $telegram->deleteWebhook();
                    $this->warn("Cleared active webhook ({$webhookInfo['url']}) so local long-polling can receive updates.");
                }

                $telegram->setMyCommands(TelegramBackupBotHandler::commandDefinitions());
            } catch (TelegramBotException $exception) {
                $this->warn('Could not prepare Telegram polling session: '.$exception->getMessage());
            }

            $this->info('Listening for Telegram backup bot updates (press Ctrl+C to stop)...');
        }

        do {
            try {
                $updates = $telegram->getUpdates($offset, $once ? 0 : $timeout);

                foreach ($updates as $update) {
                    if (isset($update['update_id'])) {
                        $offset = ((int) $update['update_id']) + 1;
                    }

                    $handler->handleUpdate($update);
                }
            } catch (TelegramBotException $exception) {
                $this->error($exception->getMessage());

                if ($once) {
                    return self::FAILURE;
                }

                sleep(3);
            }
        } while (! $once && ! $this->shouldStop);

        return self::SUCCESS;
    }
}
