<?php

namespace App\Console\Commands;

use App\Services\Telegram\TelegramBackupBotHandler;
use App\Services\Telegram\TelegramBotClient;
use App\Services\Telegram\TelegramBotException;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('telegram:backup-bot:set-webhook {--url= : Override the HTTPS webhook URL} {--delete : Remove the registered webhook (use before local polling)} {--info : Display current Telegram webhook status}')]
#[Description('Register, inspect, or remove the Telegram database backup bot webhook and slash-command menu.')]
class TelegramBackupSetWebhookCommand extends Command
{
    public function handle(TelegramBotClient $telegram): int
    {
        if (! $telegram->isConfigured()) {
            $this->error('TELEGRAM_BACKUP_BOT_TOKEN is not configured.');

            return self::FAILURE;
        }

        try {
            if ((bool) $this->option('info')) {
                $info = $telegram->getWebhookInfo();

                $this->line('Webhook URL: '.((string) ($info['url'] ?? '(none)')));
                $this->line('Pending updates: '.((int) ($info['pending_update_count'] ?? 0)));

                if (isset($info['last_error_message']) && is_string($info['last_error_message'])) {
                    $this->warn('Last error: '.$info['last_error_message']);
                }

                return self::SUCCESS;
            }

            if ((bool) $this->option('delete')) {
                $telegram->deleteWebhook();
                $this->info('Telegram backup bot webhook deleted.');

                return self::SUCCESS;
            }

            $secret = trim((string) config('database-backup.telegram.webhook_secret', ''));

            if ($secret === '') {
                $this->error('TELEGRAM_BACKUP_WEBHOOK_SECRET must be set before registering a webhook.');

                return self::FAILURE;
            }

            $url = trim((string) ($this->option('url') ?: rtrim((string) config('app.url'), '/').'/api/v1/webhooks/telegram/backup-bot'));

            if (! str_starts_with($url, 'https://')) {
                $this->error("Telegram requires an HTTPS webhook URL. Received: {$url}");

                return self::FAILURE;
            }

            $telegram->setWebhook($url, $secret);
            $telegram->setMyCommands(TelegramBackupBotHandler::commandDefinitions());
        } catch (TelegramBotException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info("Telegram backup bot webhook registered: {$url}");
        $this->info('Telegram bot slash-command menu updated.');

        return self::SUCCESS;
    }
}
