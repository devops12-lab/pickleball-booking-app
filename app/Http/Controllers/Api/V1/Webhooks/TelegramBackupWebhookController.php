<?php

namespace App\Http\Controllers\Api\V1\Webhooks;

use App\Http\Controllers\Controller;
use App\Services\Telegram\TelegramBackupBotHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Receives signed Telegram Bot API webhook updates for database backup commands.
 */
class TelegramBackupWebhookController extends Controller
{
    public function __construct(
        protected TelegramBackupBotHandler $handler,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        if (! (bool) config('database-backup.telegram.enabled', false)) {
            return response()->json(['ok' => false, 'message' => 'Not found.'], Response::HTTP_NOT_FOUND);
        }

        $expectedSecret = trim((string) config('database-backup.telegram.webhook_secret', ''));
        $providedSecret = (string) $request->header('X-Telegram-Bot-Api-Secret-Token', '');

        if ($expectedSecret === '' || $providedSecret === '' || ! hash_equals($expectedSecret, $providedSecret)) {
            return response()->json(['ok' => false, 'message' => 'Invalid webhook secret.'], Response::HTTP_FORBIDDEN);
        }

        $this->handler->handleUpdate($request->all());

        return response()->json(['ok' => true]);
    }
}
