<?php

namespace App\Support\Compat;

use App\Models\AppNotification;
use App\Models\NotificationPreference;
use App\Models\PlayerProfile;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use App\Services\Mail\MailNotifier;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * In-app notifications and per-category preferences
 * (packages/api/src/notification-types.ts).
 *
 * Players with a profile receive them through `send()`, matching the SPA's mock.
 * Venue staff and Super Admins get the same inbox through `notify()`, which
 * skips the player-profile check. When someone has switched on email for a
 * category, each new notice is also emailed to them once, after it is saved.
 */
class NotificationService
{
    /** @var list<string> */
    public const CATEGORIES = ['matches', 'tournaments', 'bookings', 'clubs', 'friends', 'platform'];

    /**
     * Missing preference rows read as these defaults, exactly as the mock does.
     *
     * @return array<string, array{in_app: bool, email: bool}>
     */
    public static function defaultPreferences(): array
    {
        return [
            'matches' => ['in_app' => true, 'email' => false],
            'tournaments' => ['in_app' => true, 'email' => false],
            'bookings' => ['in_app' => true, 'email' => true],
            'clubs' => ['in_app' => true, 'email' => false],
            'friends' => ['in_app' => true, 'email' => false],
            'platform' => ['in_app' => true, 'email' => false],
        ];
    }

    /**
     * @return array<string, array{in_app: bool, email: bool}>
     */
    public static function preferences(int $userId): array
    {
        $stored = NotificationPreference::query()
            ->where('user_id', $userId)
            ->get()
            ->keyBy('category');
        $defaults = self::defaultPreferences();
        $out = [];

        foreach (self::CATEGORIES as $category) {
            $row = $stored->get($category);
            $out[$category] = [
                'in_app' => $row === null ? $defaults[$category]['in_app'] : (bool) $row->in_app,
                'email' => $row === null ? $defaults[$category]['email'] : (bool) $row->email,
            ];
        }

        return $out;
    }

    /**
     * Create one notification if the recipient is a player and has that
     * category switched on in the app.
     */
    public static function send(
        ?int $userId,
        string $category,
        string $type,
        string $title,
        string $body,
        ?string $link = null,
        ?CarbonInterface $at = null,
        ?array $about = null,
    ): ?AppNotification {
        if ($userId === null) {
            return null;
        }

        if (! PlayerProfile::query()->where('user_id', $userId)->exists()) {
            return null;
        }

        return self::notify($userId, $category, $type, $title, $body, $link, $at, $about);
    }

    /**
     * Create one notification for any account: a player, a venue's staff or a
     * Super Admin. The category's in-app switch still applies.
     */
    public static function notify(
        ?int $userId,
        string $category,
        string $type,
        string $title,
        string $body,
        ?string $link = null,
        ?CarbonInterface $at = null,
        ?array $about = null,
    ): ?AppNotification {
        if ($userId === null || ! in_array($category, self::CATEGORIES, true)) {
            return null;
        }

        if (! (self::preferences($userId)[$category]['in_app'] ?? false)) {
            // Off in the app; it may still be wanted by email.
            self::emailCopy('notice:'.Str::orderedUuid(), $userId, $category, $type, $title, $body, $link);

            return null;
        }

        $notification = AppNotification::query()->create([
            'id' => (string) Str::orderedUuid(),
            'user_id' => $userId,
            'category' => $category,
            'type' => $type,
            'title' => $title,
            'body' => $body,
            'link' => $link,
            'about' => $about,
            'read_at' => null,
            'created_at' => $at ?? now(),
        ]);
        self::emailNotice($notification);

        return $notification;
    }

    /**
     * Like `notify()`, but the same `$dedupeKey` reaches a person only once, so
     * a retried request or a replayed offline change can't repeat it.
     *
     * @param  array<string, string>|null  $about  The event, match and court ids it is about.
     */
    public static function notifyOnce(
        string $dedupeKey,
        ?int $userId,
        string $category,
        string $type,
        string $title,
        string $body,
        ?string $link = null,
        ?array $about = null,
    ): ?AppNotification {
        if ($userId === null || ! in_array($category, self::CATEGORIES, true)) {
            return null;
        }

        if (! (self::preferences($userId)[$category]['in_app'] ?? false)) {
            self::emailCopy("notice-once:{$dedupeKey}:{$userId}", $userId, $category, $type, $title, $body, $link);

            return null;
        }

        $notification = AppNotification::query()->firstOrCreate(
            ['user_id' => $userId, 'dedupe_key' => $dedupeKey],
            [
                'id' => (string) Str::orderedUuid(),
                'category' => $category,
                'type' => $type,
                'title' => $title,
                'body' => $body,
                'link' => $link,
                'about' => $about,
            ],
        );

        if ($notification->wasRecentlyCreated) {
            self::emailNotice($notification, "notice-once:{$dedupeKey}:{$userId}");
        }

        return $notification;
    }

    /**
     * Notice types that already send their own email, so no copy goes out.
     *
     * @var list<string>
     */
    public const EMAILED_SEPARATELY = ['receipt_approved', 'subscription'];

    private static function emailNotice(AppNotification $notification, ?string $key = null): void
    {
        self::emailCopy(
            $key ?? 'notice:'.$notification->id,
            (int) $notification->user_id,
            (string) $notification->category,
            (string) $notification->type,
            (string) $notification->title,
            (string) $notification->body,
            $notification->link,
        );
    }

    /**
     * Email a notice to someone who switched on email for its category, once
     * per key. A failure here never stops the notice itself.
     */
    private static function emailCopy(string $key, int $userId, string $category, string $type, string $title, string $body, ?string $link): void
    {
        try {
            if (in_array($type, self::EMAILED_SEPARATELY, true) || ! (self::preferences($userId)[$category]['email'] ?? false)) {
                return;
            }

            $user = User::query()->find($userId);

            if ($user === null) {
                return;
            }

            // Notice links are player-app pages. Venue staff and admins open
            // the shared sign-in, which takes them to their own app.
            $path = PlayerProfile::query()->where('user_id', $user->id)->exists()
                ? ((string) $link !== '' ? (string) $link : '/home')
                : '/login';

            app(MailNotifier::class)->sendOnce($key, $user, $title, [$body], $path, 'Open in CourtFlex', unsubscribeCategory: $category);
        } catch (Throwable $error) {
            Log::warning('Notice email not queued', ['key' => $key, 'error' => $error->getMessage()]);
        }
    }

    /**
     * Everyone who works at a venue, so front desk alerts reach whoever is on.
     * The person who caused the change is left out.
     *
     * @return list<int>
     */
    public static function staffOf(Tenant $tenant, ?int $exceptUserId = null): array
    {
        return TenantUser::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', 'active')
            ->when($exceptUserId !== null, fn ($query) => $query->where('user_id', '!=', $exceptUserId))
            ->pluck('user_id')
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @return list<int>
     */
    public static function systemAdmins(?int $exceptUserId = null): array
    {
        return User::query()
            ->whereHas('tenantUsers', function ($query): void {
                $query->where('status', 'active')
                    ->whereHas('role', fn ($role) => $role->where('name', 'admin'));
            })
            ->when($exceptUserId !== null, fn ($query) => $query->whereKeyNot($exceptUserId))
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }

    /**
     * Alert everyone working at a venue.
     */
    public static function notifyStaff(
        Tenant $tenant,
        ?int $exceptUserId,
        string $category,
        string $type,
        string $title,
        string $body,
        ?string $link = null,
    ): void {
        foreach (self::staffOf($tenant, $exceptUserId) as $userId) {
            self::notify($userId, $category, $type, $title, $body, $link);
        }
    }

    /**
     * Alert the Super Admins: platform news and anything going wrong.
     */
    public static function notifyAdmins(
        ?int $exceptUserId,
        string $category,
        string $type,
        string $title,
        string $body,
        ?string $link = null,
    ): void {
        foreach (self::systemAdmins($exceptUserId) as $userId) {
            self::notify($userId, $category, $type, $title, $body, $link);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public static function payload(AppNotification $notification): array
    {
        return [
            'id' => (string) $notification->id,
            'category' => (string) $notification->category,
            'type' => (string) $notification->type,
            'title' => (string) $notification->title,
            'body' => (string) $notification->body,
            'link' => $notification->link,
            // The event, match and court it is about, on notices that name one.
            'about' => $notification->about,
            'read_at' => $notification->read_at?->toIso8601String(),
            'created_at' => $notification->created_at->toIso8601String(),
        ];
    }

    public static function firstName(string $name): string
    {
        $name = trim($name);
        $parts = preg_split('/\s+/', $name);
        $first = $parts[0] ?? $name;

        return $first !== '' ? $first : $name;
    }
}
