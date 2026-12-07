<?php

namespace App\Services\Mail;

use Throwable;

/**
 * Classifies SMTP transport exceptions into actionable categories so the
 * failover transport can decide whether to fail over, penalize provider
 * health, or halt on ambiguous post-DATA timeouts.
 */
class SmtpErrorClassifier
{
    public const CATEGORY_AUTHENTICATION = 'authentication';

    public const CATEGORY_QUOTA = 'quota';

    public const CATEGORY_CONNECTION = 'connection';

    public const CATEGORY_TIMEOUT = 'timeout';

    public const CATEGORY_CONFIGURATION = 'configuration';

    public const CATEGORY_RECIPIENT = 'recipient';

    public const CATEGORY_TRANSPORT = 'transport';

    /**
     * Classify an SMTP/transport failure.
     *
     * @return array{
     *     category: string,
     *     should_failover: bool,
     *     is_ambiguous_delivery: bool,
     *     should_penalize_health: bool,
     *     sanitized_reason: string
     * }
     */
    public function classify(Throwable $exception, bool $failoverOnAmbiguousTimeout = false): array
    {
        $raw = $exception->getMessage();
        $lower = strtolower($raw);
        $code = (int) $exception->getCode();
        $sanitized = $this->sanitizeReason($raw);

        // 1. Ambiguous post-DATA timeout / disconnect (provider may already have accepted the message)
        if ($this->isAmbiguousPostDataTimeout($lower)) {
            return [
                'category' => self::CATEGORY_TIMEOUT,
                'should_failover' => $failoverOnAmbiguousTimeout,
                'is_ambiguous_delivery' => true,
                'should_penalize_health' => false,
                'sanitized_reason' => $sanitized,
            ];
        }

        // 2. Authentication failures (SMTP 535 / 534 / 530 or auth keywords)
        if ($this->isAuthenticationError($lower, $code)) {
            return [
                'category' => self::CATEGORY_AUTHENTICATION,
                'should_failover' => true,
                'is_ambiguous_delivery' => false,
                'should_penalize_health' => true,
                'sanitized_reason' => $sanitized,
            ];
        }

        // 3. Quota / credit / rate-limit rejections (explicit quota or rate-limit SMTP replies)
        if ($this->isQuotaError($lower, $code)) {
            return [
                'category' => self::CATEGORY_QUOTA,
                'should_failover' => true,
                'is_ambiguous_delivery' => false,
                'should_penalize_health' => true,
                'sanitized_reason' => $sanitized,
            ];
        }

        // 4. Connection / DNS / TLS handshake / pre-DATA timeout errors
        if ($this->isConnectionError($lower)) {
            return [
                'category' => self::CATEGORY_CONNECTION,
                'should_failover' => true,
                'is_ambiguous_delivery' => false,
                'should_penalize_health' => true,
                'sanitized_reason' => $sanitized,
            ];
        }

        // 5. Recipient-specific rejections (e.g., invalid mailbox) — do NOT penalize provider health
        if ($this->isRecipientError($lower, $code)) {
            return [
                'category' => self::CATEGORY_RECIPIENT,
                'should_failover' => false,
                'is_ambiguous_delivery' => false,
                'should_penalize_health' => false,
                'sanitized_reason' => $sanitized,
            ];
        }

        // 6. General SMTP transport failure — fail over, but do not treat a single glitch as quota exhaustion
        return [
            'category' => self::CATEGORY_TRANSPORT,
            'should_failover' => true,
            'is_ambiguous_delivery' => false,
            'should_penalize_health' => false,
            'sanitized_reason' => $sanitized,
        ];
    }

    /**
     * Strip credentials, base64 AUTH payloads, and excessive length from error text.
     */
    public function sanitizeReason(string $reason): string
    {
        $cleaned = preg_replace('/(AUTH\s+(?:PLAIN|LOGIN)\s+)[^\s\r\n]+/i', '$1[REDACTED]', $reason) ?? $reason;
        $cleaned = preg_replace('/(password|secret|api[_-]?key|token)\s*[:=]\s*[^\s,;]+/i', '$1=[REDACTED]', $cleaned) ?? $cleaned;
        $cleaned = preg_replace('/(smtp[s]?:\/\/[^:\s]+:)[^@\s]+(@)/i', '$1[REDACTED]$2', $cleaned) ?? $cleaned;
        $cleaned = trim(preg_replace('/\s+/', ' ', $cleaned) ?? $cleaned);

        if (strlen($cleaned) > 500) {
            return substr($cleaned, 0, 497).'...';
        }

        return $cleaned !== '' ? $cleaned : 'Unknown SMTP transport error.';
    }

    private function isAmbiguousPostDataTimeout(string $lower): bool
    {
        $hasTimeoutOrDrop = str_contains($lower, 'timed out')
            || str_contains($lower, 'timeout')
            || str_contains($lower, 'connection closed unexpectedly')
            || str_contains($lower, 'broken pipe');

        if (! $hasTimeoutOrDrop) {
            return false;
        }

        return str_contains($lower, 'after data')
            || str_contains($lower, 'end of data')
            || str_contains($lower, 'while reading response to data')
            || str_contains($lower, 'response code "250"')
            || str_contains($lower, 'after sending message');
    }

    private function isAuthenticationError(string $lower, int $code): bool
    {
        if (in_array($code, [530, 534, 535], true)) {
            return true;
        }

        $patterns = [
            '535',
            '534',
            '530',
            'authentication failed',
            'failed to authenticate',
            'invalid credentials',
            'incorrect authentication data',
            'auth login',
            'auth plain',
            'unauthorized',
        ];

        foreach ($patterns as $pattern) {
            if (str_contains($lower, $pattern)) {
                return true;
            }
        }

        return false;
    }

    private function isQuotaError(string $lower, int $code): bool
    {
        $patterns = [
            'quota',
            'credit',
            'credits exhausted',
            'sending limit',
            'daily limit',
            'monthly limit',
            'rate limit',
            'too many messages',
            'too many emails',
            'limit exceeded',
            'plan limit',
            '452 4.5.3',
            '550 5.7.1 limit',
        ];

        foreach ($patterns as $pattern) {
            if (str_contains($lower, $pattern)) {
                return true;
            }
        }

        return $code === 452 && str_contains($lower, 'limit');
    }

    private function isConnectionError(string $lower): bool
    {
        $patterns = [
            'connection could not be established',
            'connection refused',
            'connection timed out',
            'connection reset',
            'could not resolve host',
            'getaddrinfo',
            'name or service not known',
            'unable to connect',
            'ssl',
            'starttls',
            'tls handshake',
            'stream_socket_client',
            'network is unreachable',
        ];

        foreach ($patterns as $pattern) {
            if (str_contains($lower, $pattern)) {
                return true;
            }
        }

        return false;
    }

    private function isRecipientError(string $lower, int $code): bool
    {
        if ($code === 550 && (str_contains($lower, 'user unknown') || str_contains($lower, 'mailbox unavailable') || str_contains($lower, 'no such user'))) {
            return true;
        }

        $patterns = [
            'user unknown',
            'no such user',
            'invalid recipient',
            'recipient address rejected',
            'mailbox not found',
        ];

        foreach ($patterns as $pattern) {
            if (str_contains($lower, $pattern)) {
                return true;
            }
        }

        return false;
    }
}
