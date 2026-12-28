<?php

namespace App\Services\Auth;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Two-step sign-in for platform administrators: setting it up, and the one check
 * every password sign-in goes through.
 */
class MfaService
{
    private const MAX_FAILURES = 5;

    private const LOCK_SECONDS = 900;

    /** A code stays valid for up to three 30-second steps, so it is remembered for longer than that. */
    private const USED_CODE_SECONDS = 120;

    public function __construct(private readonly TotpService $totp) {}

    /**
     * Why this sign-in can't continue, or null when it can.
     */
    public function refusal(User $user, mixed $code): ?string
    {
        if (! $user->mfa_enabled) {
            return null;
        }

        if (! is_string($code) || trim($code) === '') {
            return 'Enter the 6-digit code from your authenticator app.';
        }

        return $this->codeError($user, $code);
    }

    /**
     * Checks a code against the account's key. Each code works once, and repeated wrong
     * codes lock the account's second step, whatever address they come from.
     */
    public function codeError(User $user, string $code): ?string
    {
        $limiter = "mfa-failures:{$user->id}";

        if (RateLimiter::tooManyAttempts($limiter, self::MAX_FAILURES)) {
            return 'Too many wrong codes. Wait 15 minutes, then try again.';
        }

        $code = preg_replace('/\s+/', '', $code) ?? '';

        if (! $this->totp->verify((string) $user->mfa_secret, $code)) {
            RateLimiter::hit($limiter, self::LOCK_SECONDS);

            return "That code isn't right, or it has expired. Enter the newest one.";
        }

        if (! Cache::add("mfa-used:{$user->id}:{$code}", true, self::USED_CODE_SECONDS)) {
            return 'That code was already used. Wait for the next one.';
        }

        RateLimiter::clear($limiter);

        return null;
    }

    /**
     * Saves a new key that does nothing until a code from it is confirmed.
     *
     * @return array{secret: string, uri: string}
     */
    public function begin(User $user): array
    {
        $secret = $this->totp->generateSecret();
        $user->forceFill(['mfa_secret' => $secret, 'mfa_enabled' => false])->save();

        return [
            'secret' => $secret,
            'uri' => $this->totp->uri($secret, $user->email, (string) config('app.name', 'CourtFlex')),
        ];
    }

    public function confirm(User $user, string $code): ?string
    {
        if ($user->mfa_secret === null) {
            return 'Start again to get a new key.';
        }

        $error = $this->codeError($user, $code);

        if ($error === null) {
            $user->forceFill(['mfa_enabled' => true])->save();
        }

        return $error;
    }

    /**
     * Written straight to the table, so it also works when the stored key can't be read.
     */
    public function disable(User $user): void
    {
        User::query()->whereKey($user->id)->toBase()->update(['mfa_enabled' => false, 'mfa_secret' => null]);
        RateLimiter::clear("mfa-failures:{$user->id}");
    }
}
