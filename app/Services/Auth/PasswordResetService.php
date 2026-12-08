<?php

namespace App\Services\Auth;

use App\Models\User;
use App\Services\Mail\EmailSettingsService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Handles password reset token generation, email delivery, and password updates.
 *
 * Tokens are stored hashed in the password_reset_tokens table and verified
 * with Hash::check(). All active sessions (tokens) are revoked on reset.
 */
class PasswordResetService
{
    /** Reset tokens expire after this many minutes. */
    private const TOKEN_EXPIRATION_MINUTES = 60;

    public function __construct(
        protected EmailSettingsService $mail
    ) {}

    /**
     * Generate, record, and email a password reset token for the given email.
     *
     * Always returns the same shape regardless of whether the account exists
     * so callers cannot enumerate registered emails.
     *
     * @return array{reset_token_sent: bool}
     */
    public function sendResetToken(string $email): array
    {
        $normalizedEmail = strtolower(trim($email));
        $user = User::query()->where('email', $normalizedEmail)->first();

        if ($user === null || ! $user->isActive() || $user->isGoogleAuthUser()) {
            return ['reset_token_sent' => true];
        }

        $token = Str::random(64);

        DB::table('password_reset_tokens')->updateOrInsert(
            ['email' => $normalizedEmail],
            ['token' => Hash::make($token), 'created_at' => now()]
        );

        $baseUrl = rtrim((string) config('app.frontend_url', config('app.url', '')), '/');
        $resetUrl = $baseUrl.'/reset-password?'.http_build_query([
            'token' => $token,
            'email' => $normalizedEmail,
        ]);

        $this->mail->queue(
            to: $normalizedEmail,
            subject: 'Reset your CourtFlex password',
            lines: [
                "Hi {$user->name},",
                'We received a request to reset your CourtFlex password. Use the link below within '.self::TOKEN_EXPIRATION_MINUTES.' minutes to choose a new password.',
                'If you did not request a password reset, you can safely ignore this email.',
            ],
            actionUrl: $resetUrl,
            actionLabel: 'Reset password',
        );

        return ['reset_token_sent' => true];
    }

    /**
     * Reset user password using the provided token.
     */
    public function resetPassword(string $email, string $token, string $newPassword): bool
    {
        $normalizedEmail = strtolower(trim($email));

        $record = DB::table('password_reset_tokens')
            ->where('email', $normalizedEmail)
            ->where('created_at', '>=', now()->subMinutes(self::TOKEN_EXPIRATION_MINUTES))
            ->first();

        if (! $record || ! Hash::check($token, $record->token)) {
            return false;
        }

        $user = User::where('email', $normalizedEmail)->first();
        if (! $user || $user->isGoogleAuthUser()) {
            return false;
        }

        $user->update(['password' => Hash::make($newPassword)]);
        $user->tokens()->delete(); // Revoke all active sessions on password change

        DB::table('password_reset_tokens')->where('email', $normalizedEmail)->delete();

        return true;
    }
}
