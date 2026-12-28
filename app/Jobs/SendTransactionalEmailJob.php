<?php

namespace App\Jobs;

use App\Mail\CourtFlexMail;
use App\Models\EmailDeliveryLog;
use App\Services\Mail\EmailSettingsService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/**
 * Queued transactional email delivery job with controlled retries, exponential
 * backoff, and duplicate-delivery prevention via correlation ID tracking.
 */
class SendTransactionalEmailJob implements ShouldQueue
{
    use Queueable;

    /**
     * Maximum number of delivery attempts before moving to failed_jobs.
     */
    public int $tries = 3;

    /**
     * Maximum unhandled exceptions allowed before failing the job.
     */
    public int $maxExceptions = 3;

    /**
     * Maximum seconds the job may run before timing out.
     */
    public int $timeout = 60;

    public string $correlationId;

    /**
     * @param  list<string>  $lines
     */
    public function __construct(
        public readonly string $recipient,
        public readonly string $subject,
        public readonly array $lines,
        public readonly ?string $actionUrl = null,
        public readonly ?string $actionLabel = null,
        ?string $correlationId = null,
        public readonly ?string $mailer = null,
        public readonly ?string $unsubscribeUrl = null,
    ) {
        $this->correlationId = $correlationId !== null && trim($correlationId) !== ''
            ? trim($correlationId)
            : (string) Str::uuid();

        $this->onQueue((string) config('mail.queue', 'default'));
        // Sent only once the change that caused it is saved.
        $this->afterCommit();
    }

    /**
     * Backoff intervals in seconds between retries.
     *
     * @return list<int>
     */
    public function backoff(): array
    {
        return [15, 60, 180];
    }

    /**
     * Execute the job.
     */
    public function handle(EmailSettingsService $emailSettings): void
    {
        // Duplicate-delivery guard: if a prior attempt already succeeded or
        // ended in an ambiguous post-DATA timeout, do not resend blindly.
        if ($this->hasPriorSentOrAmbiguousAttempt()) {
            Log::warning('Skipping duplicate queued email delivery attempt', [
                'correlation_id' => $this->correlationId,
                'recipient' => $this->recipient,
                'subject' => $this->subject,
            ]);

            return;
        }

        $mailable = new CourtFlexMail(
            subjectLine: $this->subject,
            lines: $this->lines,
            actionUrl: $this->actionUrl,
            actionLabel: $this->actionLabel,
            correlationId: $this->correlationId,
            unsubscribeUrl: $this->unsubscribeUrl,
        );

        $mailerName = $this->mailer;

        if ($mailerName === null) {
            if ($emailSettings->isDatabaseSmtpConfigured()) {
                $emailSettings->configure();
                $mailerName = 'smtp';
            } else {
                $mailerName = (string) config('mail.default', 'failover');
            }
        }

        Mail::mailer($mailerName)->to($this->recipient)->send($mailable);
    }

    /**
     * Handle permanent job failure after retries are exhausted.
     */
    public function failed(Throwable $exception): void
    {
        Log::error('Queued transactional email permanently failed', [
            'correlation_id' => $this->correlationId,
            'recipient' => $this->recipient,
            'subject' => $this->subject,
            'mailer' => $this->mailer ?? config('mail.default'),
            'error' => $exception->getMessage(),
        ]);
    }

    private function hasPriorSentOrAmbiguousAttempt(): bool
    {
        try {
            return EmailDeliveryLog::query()
                ->where('correlation_id', $this->correlationId)
                ->whereIn('status', ['sent', 'ambiguous'])
                ->exists();
        } catch (Throwable) {
            return false;
        }
    }
}
