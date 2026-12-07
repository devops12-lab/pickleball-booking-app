<?php

use App\Jobs\SendTransactionalEmailJob;
use App\Models\EmailDeliveryLog;
use App\Services\Mail\EmailSettingsService;
use App\Services\Mail\MailDeliveryLogger;
use App\Services\Mail\MailProviderConfigValidator;
use App\Services\Mail\MailProviderHealthMonitor;
use App\Services\Mail\ResilientFailoverTransport;
use App\Services\Mail\SmtpErrorClassifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Cache::flush();

    config([
        'mail.default' => 'failover',
        'mail.from.address' => 'support@courtflex.online',
        'mail.from.name' => 'CourtFlex',
        'mail.mailers.mailtrap' => [
            'transport' => 'smtp',
            'scheme' => 'smtp',
            'host' => 'live.smtp.mailtrap.io',
            'port' => 587,
            'username' => 'api',
            'password' => 'test-mailtrap-secret',
            'auto_tls' => true,
            'require_tls' => true,
            'timeout' => 15,
            'requires_credentials' => true,
        ],
        'mail.mailers.mailjet' => [
            'transport' => 'smtp',
            'scheme' => 'smtp',
            'host' => 'in-v3.mailjet.com',
            'port' => 587,
            'username' => 'test-mailjet-key',
            'password' => 'test-mailjet-secret',
            'auto_tls' => true,
            'require_tls' => true,
            'timeout' => 15,
            'requires_credentials' => true,
        ],
        'mail.mailers.failover.mailers' => ['mailtrap', 'mailjet'],
        'mail.failover_monitoring.health_enabled' => true,
        'mail.failover_monitoring.failure_threshold' => 3,
        'mail.failover_monitoring.cooldown_seconds' => 180,
        'mail.failover_monitoring.quota_cooldown_seconds' => 900,
        'mail.failover_monitoring.persist_logs' => true,
        'mail.failover_monitoring.failover_on_ambiguous_timeout' => false,
    ]);
});

/**
 * Helper: build a Symfony Email with Envelope for transport-level tests.
 *
 * @return array{email: Email, envelope: Envelope}
 */
function makeTestMessage(string $to = 'player@example.com', string $subject = 'Court Booking Confirmed'): array
{
    $email = (new Email)
        ->from(new Address('support@courtflex.online', 'CourtFlex'))
        ->to(new Address($to))
        ->subject($subject)
        ->text('Sensitive body content that must never be persisted to logs.');

    $envelope = new Envelope(
        new Address('support@courtflex.online'),
        [new Address($to)],
    );

    return ['email' => $email, 'envelope' => $envelope];
}

/**
 * Helper: build a mock TransportInterface that either succeeds or throws.
 *
 * @param  callable(RawMessage, ?Envelope): (?SentMessage)  $handler
 */
function makeFakeTransport(string $name, callable $handler): TransportInterface
{
    return new class($name, $handler) implements TransportInterface
    {
        public int $calls = 0;

        /** @var callable(RawMessage, ?Envelope): (?SentMessage) */
        private $handler;

        public function __construct(
            private readonly string $name,
            callable $handler,
        ) {
            $this->handler = $handler;
        }

        public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
        {
            $this->calls++;

            return ($this->handler)($message, $envelope);
        }

        public function __toString(): string
        {
            return "fake://{$this->name}";
        }
    };
}

/**
 * Helper: build a ResilientFailoverTransport wired to mock provider transports.
 *
 * @param  list<string>  $order
 * @param  array<string, TransportInterface>  $transports
 */
function makeFailoverTransport(array $order, array $transports, bool $failoverOnAmbiguousTimeout = false): ResilientFailoverTransport
{
    return new ResilientFailoverTransport(
        mailerNames: $order,
        transportResolver: function (string $provider) use ($transports): TransportInterface {
            if (! isset($transports[$provider])) {
                throw new InvalidArgumentException("No fake transport registered for [{$provider}].");
            }

            return $transports[$provider];
        },
        validator: app(MailProviderConfigValidator::class),
        classifier: app(SmtpErrorClassifier::class),
        healthMonitor: app(MailProviderHealthMonitor::class),
        logger: app(MailDeliveryLogger::class),
        failoverOnAmbiguousTimeout: $failoverOnAmbiguousTimeout,
    );
}

test('1. delivers successfully via Mailtrap primary without touching Mailjet', function (): void {
    $mailtrap = makeFakeTransport('mailtrap', fn (RawMessage $m, ?Envelope $e) => new SentMessage($m, $e ?? Envelope::create($m)));
    $mailjet = makeFakeTransport('mailjet', fn (RawMessage $m, ?Envelope $e) => new SentMessage($m, $e ?? Envelope::create($m)));

    $transport = makeFailoverTransport(['mailtrap', 'mailjet'], [
        'mailtrap' => $mailtrap,
        'mailjet' => $mailjet,
    ]);

    ['email' => $email, 'envelope' => $envelope] = makeTestMessage();
    $sent = $transport->send($email, $envelope);

    expect($sent)->toBeInstanceOf(SentMessage::class)
        ->and($mailtrap->calls)->toBe(1)
        ->and($mailjet->calls)->toBe(0);

    $log = EmailDeliveryLog::first();
    expect($log)->not->toBeNull()
        ->and($log->provider)->toBe('mailtrap')
        ->and($log->attempt)->toBe(1)
        ->and($log->status)->toBe('sent')
        ->and($log->recipient)->toBe('player@example.com')
        ->and($log->subject)->toBe('Court Booking Confirmed')
        ->and($log->failure_reason)->toBeNull();
});

test('2 & 5 & 6. falls back automatically to Mailjet on Mailtrap connection failure', function (): void {
    $mailtrap = makeFakeTransport('mailtrap', function (): never {
        throw new TransportException('Connection could not be established with host "live.smtp.mailtrap.io:587": Connection refused');
    });
    $mailjet = makeFakeTransport('mailjet', fn (RawMessage $m, ?Envelope $e) => new SentMessage($m, $e ?? Envelope::create($m)));

    $transport = makeFailoverTransport(['mailtrap', 'mailjet'], [
        'mailtrap' => $mailtrap,
        'mailjet' => $mailjet,
    ]);

    ['email' => $email, 'envelope' => $envelope] = makeTestMessage();
    $sent = $transport->send($email, $envelope);

    expect($sent)->toBeInstanceOf(SentMessage::class)
        ->and($mailtrap->calls)->toBe(1)
        ->and($mailjet->calls)->toBe(1);

    $logs = EmailDeliveryLog::orderBy('attempt')->get();
    expect($logs)->toHaveCount(2)
        ->and($logs[0]->provider)->toBe('mailtrap')
        ->and($logs[0]->status)->toBe('failed')
        ->and($logs[0]->failure_category)->toBe(SmtpErrorClassifier::CATEGORY_CONNECTION)
        ->and($logs[1]->provider)->toBe('mailjet')
        ->and($logs[1]->status)->toBe('sent')
        ->and($logs[1]->correlation_id)->toBe($logs[0]->correlation_id);
});

test('3. falls back to Mailjet on Mailtrap authentication failure and redacts secrets', function (): void {
    $mailtrap = makeFakeTransport('mailtrap', function (): never {
        throw new TransportException('Failed to authenticate on SMTP server: 535 5.7.8 Authentication failed AUTH PLAIN c2VjcmV0OnBhc3M= password=supersecret', 535);
    });
    $mailjet = makeFakeTransport('mailjet', fn (RawMessage $m, ?Envelope $e) => new SentMessage($m, $e ?? Envelope::create($m)));

    $transport = makeFailoverTransport(['mailtrap', 'mailjet'], [
        'mailtrap' => $mailtrap,
        'mailjet' => $mailjet,
    ]);

    ['email' => $email, 'envelope' => $envelope] = makeTestMessage();
    $transport->send($email, $envelope);

    $failedLog = EmailDeliveryLog::where('provider', 'mailtrap')->firstOrFail();
    $sentLog = EmailDeliveryLog::where('provider', 'mailjet')->firstOrFail();

    expect($failedLog->status)->toBe('failed')
        ->and($failedLog->failure_category)->toBe(SmtpErrorClassifier::CATEGORY_AUTHENTICATION)
        ->and($failedLog->failure_reason)->not->toContain('c2VjcmV0OnBhc3M=')
        ->and($failedLog->failure_reason)->not->toContain('supersecret')
        ->and($failedLog->failure_reason)->toContain('[REDACTED]')
        ->and($sentLog->status)->toBe('sent');
});

test('4. falls back to Mailjet on Mailtrap quota rejection and enters cooldown', function (): void {
    $mailtrap = makeFakeTransport('mailtrap', function (): never {
        throw new TransportException('Expected response code "250" but got code "550", with message "550 5.7.1 Monthly sending limit exceeded / quota exhausted"', 550);
    });
    $mailjet = makeFakeTransport('mailjet', fn (RawMessage $m, ?Envelope $e) => new SentMessage($m, $e ?? Envelope::create($m)));

    $transport = makeFailoverTransport(['mailtrap', 'mailjet'], [
        'mailtrap' => $mailtrap,
        'mailjet' => $mailjet,
    ]);

    ['email' => $email1, 'envelope' => $envelope1] = makeTestMessage('first@example.com', 'First Email');
    $transport->send($email1, $envelope1);

    $health = app(MailProviderHealthMonitor::class);
    expect($health->isHealthy('mailtrap'))->toBeFalse()
        ->and($health->isHealthy('mailjet'))->toBeTrue();

    // Next email should immediately prioritize healthy Mailjet without hammering Mailtrap
    ['email' => $email2, 'envelope' => $envelope2] = makeTestMessage('second@example.com', 'Second Email');
    $transport->send($email2, $envelope2);

    expect($mailtrap->calls)->toBe(1)
        ->and($mailjet->calls)->toBe(2);

    $quotaLog = EmailDeliveryLog::where('provider', 'mailtrap')->firstOrFail();
    expect($quotaLog->failure_category)->toBe(SmtpErrorClassifier::CATEGORY_QUOTA);
});

test('7 & 11. reports and logs failure when both Mailtrap and Mailjet fail', function (): void {
    Log::spy();

    $mailtrap = makeFakeTransport('mailtrap', function (): never {
        throw new TransportException('Connection timed out connecting to live.smtp.mailtrap.io:587');
    });
    $mailjet = makeFakeTransport('mailjet', function (): never {
        throw new TransportException('535 5.7.8 Mailjet authentication failed', 535);
    });

    $transport = makeFailoverTransport(['mailtrap', 'mailjet'], [
        'mailtrap' => $mailtrap,
        'mailjet' => $mailjet,
    ]);

    ['email' => $email, 'envelope' => $envelope] = makeTestMessage();

    expect(fn () => $transport->send($email, $envelope))
        ->toThrow(TransportException::class, 'All SMTP failover providers failed');

    $logs = EmailDeliveryLog::orderBy('attempt')->get();
    expect($logs)->toHaveCount(2)
        ->and($logs[0]->provider)->toBe('mailtrap')
        ->and($logs[0]->status)->toBe('failed')
        ->and($logs[1]->provider)->toBe('mailjet')
        ->and($logs[1]->status)->toBe('failed');
});

test('8. validates invalid SMTP configuration and fails over to valid secondary provider', function (): void {
    config([
        'mail.mailers.mailtrap.username' => '',
        'mail.mailers.mailtrap.password' => '',
    ]);

    $mailtrap = makeFakeTransport('mailtrap', fn (RawMessage $m, ?Envelope $e) => new SentMessage($m, $e ?? Envelope::create($m)));
    $mailjet = makeFakeTransport('mailjet', fn (RawMessage $m, ?Envelope $e) => new SentMessage($m, $e ?? Envelope::create($m)));

    $transport = makeFailoverTransport(['mailtrap', 'mailjet'], [
        'mailtrap' => $mailtrap,
        'mailjet' => $mailjet,
    ]);

    ['email' => $email, 'envelope' => $envelope] = makeTestMessage();
    $transport->send($email, $envelope);

    expect($mailtrap->calls)->toBe(0)
        ->and($mailjet->calls)->toBe(1);

    $configFailure = EmailDeliveryLog::where('provider', 'mailtrap')->firstOrFail();
    expect($configFailure->failure_category)->toBe(SmtpErrorClassifier::CATEGORY_CONFIGURATION)
        ->and($configFailure->failure_reason)->toContain('missing SMTP username credentials');
});

test('8b. throws when all configured failover providers have invalid SMTP settings', function (): void {
    config([
        'mail.mailers.mailtrap.port' => 0,
        'mail.mailers.mailjet.password' => '',
    ]);

    $transport = makeFailoverTransport(['mailtrap', 'mailjet'], []);
    ['email' => $email, 'envelope' => $envelope] = makeTestMessage();

    expect(fn () => $transport->send($email, $envelope))
        ->toThrow(TransportException::class, 'All SMTP failover providers failed');
});

test('9. respects configurable provider ordering (mailjet primary -> mailtrap secondary)', function (): void {
    $mailtrap = makeFakeTransport('mailtrap', fn (RawMessage $m, ?Envelope $e) => new SentMessage($m, $e ?? Envelope::create($m)));
    $mailjet = makeFakeTransport('mailjet', fn (RawMessage $m, ?Envelope $e) => new SentMessage($m, $e ?? Envelope::create($m)));

    $transport = makeFailoverTransport(['mailjet', 'mailtrap'], [
        'mailtrap' => $mailtrap,
        'mailjet' => $mailjet,
    ]);

    ['email' => $email, 'envelope' => $envelope] = makeTestMessage();
    $transport->send($email, $envelope);

    expect($mailjet->calls)->toBe(1)
        ->and($mailtrap->calls)->toBe(0);

    $log = EmailDeliveryLog::firstOrFail();
    expect($log->provider)->toBe('mailjet')
        ->and($log->status)->toBe('sent');
});

test('10. queues transactional email job with retry policy and duplicate-delivery prevention', function (): void {
    Queue::fake();

    $queued = app(EmailSettingsService::class)->queue(
        'player@example.com',
        'Queued Welcome',
        ['Welcome to CourtFlex!'],
    );

    expect($queued)->toBeTrue();

    Queue::assertPushed(SendTransactionalEmailJob::class, function (SendTransactionalEmailJob $job): bool {
        return $job->recipient === 'player@example.com'
            && $job->subject === 'Queued Welcome'
            && $job->tries === 3
            && $job->backoff() === [15, 60, 180]
            && $job->correlationId !== '';
    });
});

test('10b & 12. prevents duplicate email delivery on retry when correlation ID already succeeded or timed out ambiguously', function (): void {
    Mail::fake();

    $correlationId = '11111111-2222-3333-4444-555555555555';

    EmailDeliveryLog::create([
        'correlation_id' => $correlationId,
        'recipient' => 'player@example.com',
        'subject' => 'Booking Receipt',
        'provider' => 'mailtrap',
        'attempt' => 1,
        'status' => 'sent',
        'attempted_at' => now(),
    ]);

    $job = new SendTransactionalEmailJob(
        recipient: 'player@example.com',
        subject: 'Booking Receipt',
        lines: ['Receipt line'],
        correlationId: $correlationId,
    );

    $job->handle(app(EmailSettingsService::class));

    Mail::assertNothingSent();
});

test('12b. halts failover on ambiguous post-DATA timeout to prevent duplicate delivery', function (): void {
    $mailtrap = makeFakeTransport('mailtrap', function (): never {
        throw new TransportException('Connection timed out while reading response to DATA');
    });
    $mailjet = makeFakeTransport('mailjet', fn (RawMessage $m, ?Envelope $e) => new SentMessage($m, $e ?? Envelope::create($m)));

    $transport = makeFailoverTransport(['mailtrap', 'mailjet'], [
        'mailtrap' => $mailtrap,
        'mailjet' => $mailjet,
    ], failoverOnAmbiguousTimeout: false);

    ['email' => $email, 'envelope' => $envelope] = makeTestMessage();

    expect(fn () => $transport->send($email, $envelope))
        ->toThrow(TransportException::class, 'Ambiguous SMTP timeout after DATA');

    expect($mailtrap->calls)->toBe(1)
        ->and($mailjet->calls)->toBe(0);

    $log = EmailDeliveryLog::firstOrFail();
    expect($log->status)->toBe('ambiguous')
        ->and($log->failure_category)->toBe(SmtpErrorClassifier::CATEGORY_TIMEOUT);
});

test('12c. requires multiple consecutive connection failures before degrading provider health', function (): void {
    $monitor = app(MailProviderHealthMonitor::class);

    $monitor->recordFailure('mailtrap', SmtpErrorClassifier::CATEGORY_CONNECTION, true);
    expect($monitor->isHealthy('mailtrap'))->toBeTrue();

    $monitor->recordFailure('mailtrap', SmtpErrorClassifier::CATEGORY_CONNECTION, true);
    expect($monitor->isHealthy('mailtrap'))->toBeTrue();

    // 3rd consecutive failure reaches threshold=3 -> degraded
    $monitor->recordFailure('mailtrap', SmtpErrorClassifier::CATEGORY_CONNECTION, true);
    expect($monitor->isHealthy('mailtrap'))->toBeFalse();

    // A successful send resets health immediately
    $monitor->recordSuccess('mailtrap');
    expect($monitor->isHealthy('mailtrap'))->toBeTrue();
});

test('mail:failover-status command reports provider status and exits cleanly when valid', function (): void {
    $this->artisan('mail:failover-status')
        ->expectsOutputToContain('Default mailer: failover')
        ->expectsOutputToContain('Failover order: mailtrap -> mailjet')
        ->assertSuccessful();
});
