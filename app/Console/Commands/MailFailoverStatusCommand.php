<?php

namespace App\Console\Commands;

use App\Services\Mail\MailProviderConfigValidator;
use App\Services\Mail\MailProviderHealthMonitor;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;
use Throwable;

#[Signature('mail:failover-status {--reset : Reset cached provider health cooldowns} {--test= : Optional recipient email address to send a live test email}')]
#[Description('Inspect SMTP failover provider order, configuration validity, and health state.')]
class MailFailoverStatusCommand extends Command
{
    public function handle(
        MailProviderConfigValidator $validator,
        MailProviderHealthMonitor $healthMonitor,
    ): int {
        /** @var list<string> $providers */
        $providers = array_values(array_filter(
            (array) config('mail.mailers.failover.mailers', []),
            static fn ($name): bool => is_string($name) && trim($name) !== '',
        ));

        if ($this->option('reset')) {
            foreach ($providers as $provider) {
                $healthMonitor->reset($provider);
            }
            $this->info('Cleared cached SMTP failover health state for all configured providers.');
        }

        $this->line('Default mailer: '.(string) config('mail.default'));
        $this->line('Failover order: '.($providers !== [] ? implode(' -> ', $providers) : '(none)'));
        $this->line('From address: '.(string) config('mail.from.address'));
        $this->newLine();

        $rows = [];
        $hasValidProvider = false;

        foreach ($providers as $index => $provider) {
            $errors = $validator->validate($provider);
            $status = $healthMonitor->getStatus($provider);
            $mailerConfig = config("mail.mailers.{$provider}", []);

            if ($errors === []) {
                $hasValidProvider = true;
            }

            $rows[] = [
                'priority' => $index + 1,
                'provider' => $provider,
                'host' => is_array($mailerConfig) ? (string) ($mailerConfig['host'] ?? '-') : '-',
                'port' => is_array($mailerConfig) ? (string) ($mailerConfig['port'] ?? '-') : '-',
                'config' => $errors === [] ? 'valid' : 'invalid: '.implode('; ', $errors),
                'health' => $status['healthy'] ? 'healthy' : 'degraded until '.$status['degraded_until'],
                'failures' => $status['consecutive_failures'],
            ];
        }

        $this->table(
            ['Priority', 'Provider', 'Host', 'Port', 'Config', 'Health', 'Consecutive Failures'],
            $rows,
        );

        $testRecipient = $this->option('test');
        if (is_string($testRecipient) && trim($testRecipient) !== '') {
            try {
                Mail::raw(
                    'CourtFlex SMTP failover connectivity test sent at '.now()->toIso8601String().'.',
                    function ($message) use ($testRecipient): void {
                        $message->to(trim($testRecipient))
                            ->subject('CourtFlex SMTP Failover Test');
                    },
                );

                $this->info("Test email dispatched to {$testRecipient}. Inspect email_delivery_logs for provider details.");
            } catch (Throwable $exception) {
                $this->error('Test email failed: '.$exception->getMessage());

                return self::FAILURE;
            }
        }

        return $hasValidProvider ? self::SUCCESS : self::FAILURE;
    }
}
