<?php

namespace App\Services\Mail;

use App\Models\EmailDeliveryLog;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Records email delivery attempts to Laravel logs and the email_delivery_logs
 * table without storing SMTP credentials, API secrets, or message bodies.
 */
class MailDeliveryLogger
{
    public function recordSuccess(
        string $correlationId,
        string $recipient,
        string $subject,
        string $provider,
        int $attempt,
        ?string $messageId = null,
    ): void {
        $timestamp = now();

        $this->writeAppLog('info', 'Email delivered via SMTP failover', [
            'correlation_id' => $correlationId,
            'message_id' => $messageId,
            'recipient' => $recipient,
            'subject' => $this->truncateSubject($subject),
            'provider' => $provider,
            'attempt' => $attempt,
            'status' => 'sent',
            'attempted_at' => $timestamp->toIso8601String(),
        ]);

        $this->persist([
            'correlation_id' => $correlationId,
            'message_id' => $messageId,
            'recipient' => $this->truncate($recipient, 255),
            'subject' => $this->truncateSubject($subject),
            'provider' => $provider,
            'attempt' => $attempt,
            'status' => 'sent',
            'failure_category' => null,
            'failure_reason' => null,
            'attempted_at' => $timestamp,
        ]);
    }

    public function recordFailure(
        string $correlationId,
        string $recipient,
        string $subject,
        string $provider,
        int $attempt,
        string $category,
        string $sanitizedReason,
        bool $ambiguous = false,
        ?string $messageId = null,
    ): void {
        $timestamp = now();
        $status = $ambiguous ? 'ambiguous' : 'failed';

        $this->writeAppLog($ambiguous ? 'error' : 'warning', 'SMTP delivery attempt failed', [
            'correlation_id' => $correlationId,
            'message_id' => $messageId,
            'recipient' => $recipient,
            'subject' => $this->truncateSubject($subject),
            'provider' => $provider,
            'attempt' => $attempt,
            'status' => $status,
            'failure_category' => $category,
            'failure_reason' => $sanitizedReason,
            'attempted_at' => $timestamp->toIso8601String(),
        ]);

        $this->persist([
            'correlation_id' => $correlationId,
            'message_id' => $messageId,
            'recipient' => $this->truncate($recipient, 255),
            'subject' => $this->truncateSubject($subject),
            'provider' => $provider,
            'attempt' => $attempt,
            'status' => $status,
            'failure_category' => $category,
            'failure_reason' => $sanitizedReason,
            'attempted_at' => $timestamp,
        ]);
    }

    public function recordAllProvidersFailed(
        string $correlationId,
        string $recipient,
        string $subject,
        int $totalAttempts,
        string $summary,
    ): void {
        $this->writeAppLog('error', 'All SMTP failover providers failed', [
            'correlation_id' => $correlationId,
            'recipient' => $recipient,
            'subject' => $this->truncateSubject($subject),
            'total_attempts' => $totalAttempts,
            'summary' => $summary,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function persist(array $attributes): void
    {
        if (! (bool) config('mail.failover_monitoring.persist_logs', true)) {
            return;
        }

        try {
            EmailDeliveryLog::create($attributes);
        } catch (Throwable $e) {
            $this->writeAppLog('warning', 'Failed to persist email delivery log row', [
                'correlation_id' => $attributes['correlation_id'] ?? null,
                'provider' => $attributes['provider'] ?? null,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function writeAppLog(string $level, string $message, array $context): void
    {
        $channel = config('mail.failover_monitoring.log_channel');

        try {
            if (is_string($channel) && $channel !== '') {
                Log::channel($channel)->log($level, $message, $context);

                return;
            }

            Log::log($level, $message, $context);
        } catch (Throwable) {
            Log::log($level, $message, $context);
        }
    }

    private function truncateSubject(string $subject): string
    {
        return $this->truncate($subject !== '' ? $subject : '(no subject)', 255);
    }

    private function truncate(string $value, int $maxLength): string
    {
        if (strlen($value) <= $maxLength) {
            return $value;
        }

        return substr($value, 0, $maxLength - 3).'...';
    }
}
