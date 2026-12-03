<?php

namespace App\Services\Telegram;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Zero-dependency Laravel HTTP client for the Telegram Bot API.
 */
class TelegramBotClient
{
    public function isConfigured(): bool
    {
        $token = config('database-backup.telegram.bot_token');

        return is_string($token) && trim($token) !== '';
    }

    /**
     * Fetch basic information about the configured bot.
     *
     * @return array<string, mixed>
     */
    public function getMe(): array
    {
        return $this->request('getMe');
    }

    /**
     * Send a text message to a Telegram chat, group, or channel.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function sendMessage(string|int $chatId, string $text, array $options = []): array
    {
        $payload = array_merge([
            'chat_id' => (string) $chatId,
            'text' => $text,
            'parse_mode' => 'HTML',
            'disable_web_page_preview' => true,
        ], $options);

        return $this->request('sendMessage', $payload);
    }

    /**
     * Stream a local file to a Telegram chat or channel via sendDocument.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function sendDocument(
        string|int $chatId,
        string $filePath,
        string $filename,
        ?string $caption = null,
        array $options = [],
    ): array {
        if (! is_file($filePath) || ! is_readable($filePath)) {
            throw new TelegramBotException('The backup archive file could not be read for Telegram upload.');
        }

        $stream = @fopen($filePath, 'rb');

        if ($stream === false) {
            throw new TelegramBotException('Unable to open backup archive stream for Telegram upload.');
        }

        $fields = array_merge([
            'chat_id' => (string) $chatId,
            'parse_mode' => 'HTML',
        ], $options);

        if ($caption !== null && $caption !== '') {
            $fields['caption'] = mb_substr($caption, 0, 1024);
        }

        foreach ($fields as $key => $value) {
            if (is_array($value)) {
                $fields[$key] = json_encode($value, JSON_THROW_ON_ERROR);
            }
        }

        try {
            $response = Http::timeout($this->timeout())
                ->connectTimeout(15)
                ->attach('document', $stream, $filename)
                ->post($this->endpoint('sendDocument'), $fields);
        } catch (Throwable $exception) {
            throw new TelegramBotException(
                $this->sanitize($exception->getMessage()),
                0,
                $exception
            );
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        return $this->unwrap($response, 'sendDocument');
    }

    /**
     * Acknowledge an inline keyboard callback button press.
     *
     * @return array<string, mixed>
     */
    public function answerCallbackQuery(
        string $callbackQueryId,
        ?string $text = null,
        bool $showAlert = false,
    ): array {
        $payload = [
            'callback_query_id' => $callbackQueryId,
            'show_alert' => $showAlert,
        ];

        if ($text !== null && $text !== '') {
            $payload['text'] = mb_substr($text, 0, 200);
        }

        return $this->request('answerCallbackQuery', $payload);
    }

    /**
     * Register the HTTPS webhook URL and secret token with Telegram.
     *
     * @param  list<string>  $allowedUpdates
     * @return array<string, mixed>
     */
    public function setWebhook(
        string $url,
        string $secretToken,
        array $allowedUpdates = ['message', 'callback_query'],
    ): array {
        return $this->request('setWebhook', [
            'url' => $url,
            'secret_token' => $secretToken,
            'allowed_updates' => $allowedUpdates,
            'drop_pending_updates' => false,
        ]);
    }

    /**
     * Remove the currently registered webhook (required before long-polling).
     *
     * @return array<string, mixed>
     */
    public function deleteWebhook(bool $dropPendingUpdates = false): array
    {
        return $this->request('deleteWebhook', [
            'drop_pending_updates' => $dropPendingUpdates,
        ]);
    }

    /**
     * Inspect current Telegram webhook status.
     *
     * @return array<string, mixed>
     */
    public function getWebhookInfo(): array
    {
        return $this->request('getWebhookInfo');
    }

    /**
     * Register the bot's slash-command menu in Telegram clients.
     *
     * @param  list<array{command: string, description: string}>  $commands
     * @return array<string, mixed>
     */
    public function setMyCommands(array $commands): array
    {
        return $this->request('setMyCommands', [
            'commands' => $commands,
        ]);
    }

    /**
     * Poll Telegram updates via getUpdates (for local development/testing).
     *
     * @param  list<string>  $allowedUpdates
     * @return list<array<string, mixed>>
     */
    public function getUpdates(
        ?int $offset = null,
        int $timeout = 25,
        array $allowedUpdates = ['message', 'callback_query'],
    ): array {
        $payload = [
            'timeout' => max(0, min(50, $timeout)),
            'allowed_updates' => $allowedUpdates,
        ];

        if ($offset !== null) {
            $payload['offset'] = $offset;
        }

        $result = $this->request('getUpdates', $payload, max(15, $timeout + 15));

        return is_array($result) ? array_values($result) : [];
    }

    /**
     * Escape dynamic strings for Telegram HTML parse_mode.
     */
    public static function escapeHtml(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function request(string $method, array $payload = [], ?int $timeout = null): array
    {
        try {
            $response = Http::timeout($timeout ?? 30)
                ->connectTimeout(15)
                ->acceptJson()
                ->post($this->endpoint($method), $payload);
        } catch (Throwable $exception) {
            throw new TelegramBotException(
                $this->sanitize($exception->getMessage()),
                0,
                $exception
            );
        }

        return $this->unwrap($response, $method);
    }

    /**
     * @return array<string, mixed>
     */
    private function unwrap(Response $response, string $method): array
    {
        $json = $response->json();

        if (! $response->successful() || ! is_array($json) || ($json['ok'] ?? false) !== true) {
            $description = is_array($json) && is_string($json['description'] ?? null)
                ? $json['description']
                : "HTTP {$response->status()}";

            throw new TelegramBotException(
                $this->sanitize("Telegram API {$method} failed: {$description}")
            );
        }

        $result = $json['result'] ?? [];

        return is_array($result) ? $result : ['result' => $result];
    }

    private function endpoint(string $method): string
    {
        $token = trim((string) config('database-backup.telegram.bot_token', ''));

        if ($token === '') {
            throw new TelegramBotException('TELEGRAM_BACKUP_BOT_TOKEN is not configured.');
        }

        $baseUrl = rtrim((string) config('database-backup.telegram.api_base_url', 'https://api.telegram.org'), '/');

        return "{$baseUrl}/bot{$token}/{$method}";
    }

    private function timeout(): int
    {
        return max(10, (int) config('database-backup.telegram.http_timeout', 300));
    }

    private function sanitize(string $message): string
    {
        $token = trim((string) config('database-backup.telegram.bot_token', ''));

        if ($token !== '') {
            $message = str_replace($token, '[redacted-telegram-token]', $message);
        }

        return mb_substr(trim($message), 0, 1500);
    }
}
