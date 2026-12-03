<?php

namespace App\Services\Telegram;

use RuntimeException;

/**
 * Thrown when the Telegram Bot API returns an error or cannot be reached.
 *
 * Exception messages are always sanitized so bot tokens are never leaked.
 */
class TelegramBotException extends RuntimeException {}
