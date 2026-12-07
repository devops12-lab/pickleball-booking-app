<?php

namespace App\Services\Mail;

/**
 * Validates SMTP mailer configuration before attempting delivery so missing
 * credentials or invalid hosts/ports fail cleanly and trigger failover.
 */
class MailProviderConfigValidator
{
    /**
     * Validate a configured mailer by name.
     *
     * @param  array<string, mixed>|null  $mailerConfig
     * @return list<string> Validation error messages (empty when valid).
     */
    public function validate(string $mailerName, ?array $mailerConfig = null): array
    {
        $config = $mailerConfig ?? config("mail.mailers.{$mailerName}");

        if (! is_array($config)) {
            return ["Mailer [{$mailerName}] is not defined in config/mail.php."];
        }

        $transport = (string) ($config['transport'] ?? '');

        if ($transport === '') {
            return ["Mailer [{$mailerName}] is missing a transport driver."];
        }

        if ($transport !== 'smtp') {
            return [];
        }

        $errors = [];

        $host = trim((string) ($config['host'] ?? ''));
        if ($host === '') {
            $errors[] = "Mailer [{$mailerName}] is missing an SMTP host.";
        }

        $port = (int) ($config['port'] ?? 0);
        if ($port < 1 || $port > 65535) {
            $errors[] = "Mailer [{$mailerName}] has an invalid SMTP port [{$port}].";
        }

        $timeout = $config['timeout'] ?? null;
        if ($timeout !== null && (! is_numeric($timeout) || (int) $timeout < 1)) {
            $errors[] = "Mailer [{$mailerName}] has an invalid timeout value.";
        }

        $requiresCredentials = (bool) ($config['requires_credentials'] ?? false);
        if ($requiresCredentials) {
            $username = trim((string) ($config['username'] ?? ''));
            $password = trim((string) ($config['password'] ?? ''));

            if ($username === '') {
                $errors[] = "Mailer [{$mailerName}] is missing SMTP username credentials.";
            }

            if ($password === '') {
                $errors[] = "Mailer [{$mailerName}] is missing SMTP password credentials.";
            }
        }

        return $errors;
    }

    /**
     * Check whether a mailer passes configuration validation.
     *
     * @param  array<string, mixed>|null  $mailerConfig
     */
    public function isValid(string $mailerName, ?array $mailerConfig = null): bool
    {
        return $this->validate($mailerName, $mailerConfig) === [];
    }
}
