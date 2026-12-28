<?php

namespace App\Services\Mail;

use App\Models\User;
use App\Support\Compat\NotificationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;

/**
 * Sends one email to one account, once. Every email is queued, goes out
 * only after the change that caused it is saved, and is recorded by a key so
 * it is never sent twice.
 */
class MailNotifier
{
    public function __construct(private EmailSettingsService $mail) {}

    /**
     * @param  list<string>  $lines
     * @param  string|null  $unsubscribeCategory  For emails sent because of a notification setting: the setting a one-click link turns off.
     * @param  bool  $isAccountNotice  Security and account emails reach suspended and unconfirmed accounts too.
     */
    public function sendOnce(
        string $key,
        User $user,
        string $subject,
        array $lines,
        ?string $path = null,
        ?string $actionLabel = null,
        ?string $unsubscribeCategory = null,
        bool $isAccountNotice = false,
    ): bool {
        if (trim((string) $user->email) === '' || $user->account_status === 'deleted') {
            return false;
        }

        if (! $isAccountNotice && (! $user->isActive() || $user->email_verified_at === null)) {
            return false;
        }

        $claimed = DB::table('email_dispatches')->insertOrIgnore([
            'dedupe_key' => $key,
            'user_id' => $user->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        if ($claimed !== 1) {
            return false;
        }

        $queued = $this->mail->queue(
            (string) $user->email,
            $subject,
            $lines,
            $path === null ? null : $this->url($path),
            $actionLabel,
            'cf-'.sha1($key),
            $unsubscribeCategory === null ? null : self::unsubscribeUrl($user, $unsubscribeCategory),
        );

        // Not sent because email is off: let a later attempt try again.
        if (! $queued) {
            DB::table('email_dispatches')->where('dedupe_key', $key)->delete();
        }

        return $queued;
    }

    /**
     * A link that turns off one kind of email for one person, with no sign-in.
     * Only the path is signed: behind the HTTPS proxy the app may see another
     * scheme or host than the one in the email.
     */
    public static function unsubscribeUrl(User $user, string $category): string
    {
        $path = URL::signedRoute('email.unsubscribe', ['user' => $user->id, 'category' => $category], absolute: false);

        return rtrim((string) config('app.url'), '/').$path;
    }

    public function url(string $path): string
    {
        return preg_match('#^https?://#i', $path) === 1 ? $path : $this->mail->frontendUrl($path);
    }

    /** @return list<string> */
    public static function categories(): array
    {
        return NotificationService::CATEGORIES;
    }
}
