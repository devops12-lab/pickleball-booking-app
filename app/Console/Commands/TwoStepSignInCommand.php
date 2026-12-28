<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\AuditLogService;
use App\Services\Auth\MfaService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Two-step sign-in from the server: how a system administrator turns it on, and
 * the way back in for an administrator who lost their phone.
 */
#[Signature('admin:two-step {email : The administrator\'s email} {--disable : Turn it off, for a lost phone}')]
#[Description('Turn two-step sign-in on or off for an admin or sysadmin account.')]
class TwoStepSignInCommand extends Command
{
    public function handle(MfaService $mfa, AuditLogService $auditLogs): int
    {
        $user = User::query()->where('email', strtolower(trim((string) $this->argument('email'))))->first();

        if ($user === null || (! $user->isAdmin() && ! $user->isSysadmin())) {
            $this->error('No admin or sysadmin account has that email.');

            return self::FAILURE;
        }

        if ($this->option('disable')) {
            $mfa->disable($user);
            $auditLogs->log(action: 'auth.mfa_disabled', user: $user, newValues: ['by' => 'server command']);
            $this->info("Two-step sign-in is off for {$user->email}.");

            return self::SUCCESS;
        }

        if ($user->mfa_enabled) {
            $this->warn('Two-step sign-in is already on. Use --disable first to start over.');

            return self::FAILURE;
        }

        $this->line('Add this key to an authenticator app: '.$mfa->begin($user)['secret']);
        $error = $mfa->confirm($user, (string) $this->ask('6-digit code from the app'));

        if ($error !== null) {
            $this->error($error);

            return self::FAILURE;
        }

        $auditLogs->log(action: 'auth.mfa_enabled', user: $user, newValues: ['by' => 'server command']);
        $this->info("Two-step sign-in is on for {$user->email}.");

        return self::SUCCESS;
    }
}
