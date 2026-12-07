<?php

namespace App\Services\Mail;

use Closure;
use Illuminate\Support\Str;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Message;
use Symfony\Component\Mime\RawMessage;
use Throwable;

/**
 * Production-ready SMTP failover transport with provider config validation,
 * error classification, cache-backed health cooldowns, structured delivery
 * logging, and duplicate-delivery protection on ambiguous post-DATA timeouts.
 */
class ResilientFailoverTransport implements TransportInterface
{
    public const CORRELATION_HEADER = 'X-CourtFlex-Correlation-Id';

    /**
     * @param  list<string>  $mailerNames
     * @param  Closure(string): TransportInterface  $transportResolver
     */
    public function __construct(
        private readonly array $mailerNames,
        private readonly Closure $transportResolver,
        private readonly MailProviderConfigValidator $validator,
        private readonly SmtpErrorClassifier $classifier,
        private readonly MailProviderHealthMonitor $healthMonitor,
        private readonly MailDeliveryLogger $logger,
        private readonly bool $failoverOnAmbiguousTimeout = false,
    ) {}

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        if ($this->mailerNames === []) {
            throw new TransportException('No SMTP failover providers are configured in MAIL_FAILOVER_ORDER.');
        }

        $correlationId = $this->resolveCorrelationId($message);
        $recipient = $this->extractRecipient($message, $envelope);
        $subject = $this->extractSubject($message);

        $orderedProviders = $this->healthMonitor->prioritize($this->mailerNames);
        $attempt = 0;
        $errors = [];
        $lastException = null;

        foreach ($orderedProviders as $provider) {
            $attempt++;

            $configErrors = $this->validator->validate($provider);
            if ($configErrors !== []) {
                $reason = $this->classifier->sanitizeReason(implode('; ', $configErrors));

                $this->logger->recordFailure(
                    correlationId: $correlationId,
                    recipient: $recipient,
                    subject: $subject,
                    provider: $provider,
                    attempt: $attempt,
                    category: SmtpErrorClassifier::CATEGORY_CONFIGURATION,
                    sanitizedReason: $reason,
                );

                $errors[] = "[{$provider}] (configuration): {$reason}";

                continue;
            }

            try {
                $transport = ($this->transportResolver)($provider);
                $sentMessage = $transport->send($message, $envelope);

                $this->healthMonitor->recordSuccess($provider);

                $this->logger->recordSuccess(
                    correlationId: $correlationId,
                    recipient: $recipient,
                    subject: $subject,
                    provider: $provider,
                    attempt: $attempt,
                    messageId: $sentMessage?->getMessageId(),
                );

                return $sentMessage;
            } catch (Throwable $exception) {
                $lastException = $exception;
                $classification = $this->classifier->classify($exception, $this->failoverOnAmbiguousTimeout);

                $this->logger->recordFailure(
                    correlationId: $correlationId,
                    recipient: $recipient,
                    subject: $subject,
                    provider: $provider,
                    attempt: $attempt,
                    category: $classification['category'],
                    sanitizedReason: $classification['sanitized_reason'],
                    ambiguous: $classification['is_ambiguous_delivery'],
                );

                $this->healthMonitor->recordFailure(
                    provider: $provider,
                    category: $classification['category'],
                    penalizeHealth: $classification['should_penalize_health'],
                );

                $errors[] = "[{$provider}] ({$classification['category']}): {$classification['sanitized_reason']}";

                if (! $classification['should_failover']) {
                    $prefix = $classification['is_ambiguous_delivery']
                        ? "Ambiguous SMTP timeout after DATA on provider [{$provider}]; failover halted to prevent duplicate delivery"
                        : "SMTP delivery rejected by provider [{$provider}]";

                    throw new TransportException(
                        "{$prefix}: {$classification['sanitized_reason']}",
                        (int) $exception->getCode(),
                        $exception,
                    );
                }
            }
        }

        $summary = implode(' | ', $errors);

        $this->logger->recordAllProvidersFailed(
            correlationId: $correlationId,
            recipient: $recipient,
            subject: $subject,
            totalAttempts: $attempt,
            summary: $summary,
        );

        throw new TransportException(
            "All SMTP failover providers failed: {$summary}",
            0,
            $lastException,
        );
    }

    public function __toString(): string
    {
        return 'failover('.implode(' ', $this->mailerNames).')';
    }

    private function resolveCorrelationId(RawMessage $message): string
    {
        if ($message instanceof Message) {
            $headers = $message->getHeaders();
            if ($headers->has(self::CORRELATION_HEADER)) {
                $existing = trim((string) $headers->get(self::CORRELATION_HEADER)?->getBodyAsString());
                if ($existing !== '') {
                    return $existing;
                }
            }

            $correlationId = (string) Str::uuid();
            $headers->addTextHeader(self::CORRELATION_HEADER, $correlationId);

            return $correlationId;
        }

        return (string) Str::uuid();
    }

    private function extractRecipient(RawMessage $message, ?Envelope $envelope): string
    {
        if ($envelope !== null && $envelope->getRecipients() !== []) {
            return implode(', ', array_map(
                static fn ($address): string => $address->getAddress(),
                $envelope->getRecipients(),
            ));
        }

        if ($message instanceof Message) {
            $toHeader = $message->getHeaders()->get('To');
            if ($toHeader !== null) {
                $value = trim($toHeader->getBodyAsString());
                if ($value !== '') {
                    return $value;
                }
            }
        }

        return 'unknown';
    }

    private function extractSubject(RawMessage $message): string
    {
        if ($message instanceof Message) {
            $subjectHeader = $message->getHeaders()->get('Subject');
            if ($subjectHeader !== null) {
                $subject = trim($subjectHeader->getBodyAsString());
                if ($subject !== '') {
                    return $subject;
                }
            }
        }

        return '(no subject)';
    }
}
