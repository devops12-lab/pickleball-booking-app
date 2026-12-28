<?php

namespace App\Support\Compat;

use App\Models\Announcement;
use App\Models\PlatformSetting;
use App\Models\SubscriptionPlan;
use Carbon\CarbonImmutable;

/**
 * The public and Super Admin platform contract in
 * packages/api/src/admin-types.ts and platform-hooks.ts.
 */
class PlatformView
{
    /**
     * The most courts a venue may set up during sign-up, whatever its plan says.
     */
    private const SIGNUP_MAX_COURTS = 10;

    private const DEFAULTS = [
        'trial_days' => 14,
        'booking_hold_minutes' => 2,
        'max_player_clubs' => 3,
        'location_change_cooldown_days' => 30,
        'venue_signups_open' => true,
        'support_email' => 'support@courtflex.test',
        'support_phone' => '0917 555 0100',
        'support_facebook_url' => '',
    ];

    /**
     * How often a player may move their ranking home barangay. 0 disables the
     * cooldown; the leaderboards always recompute from the live location.
     */
    public static function locationChangeCooldownDays(): int
    {
        $days = (int) PlatformSetting::get('location_change_cooldown_days', self::DEFAULTS['location_change_cooldown_days']);

        return max(0, min(365, $days));
    }

    /**
     * How long a GCash/Maya booking holds its court while the receipt is sent.
     */
    public static function bookingHoldMinutes(): int
    {
        $minutes = (int) PlatformSetting::get('booking_hold_minutes', self::DEFAULTS['booking_hold_minutes']);

        return max(1, min(60, $minutes));
    }

    /**
     * Courts a new venue may start with: its trial runs on the Starter plan, so
     * its limit is the cap, never more than the sign-up form offers.
     */
    public static function trialCourtLimit(): int
    {
        $limit = SubscriptionPlan::query()->where('slug', 'starter')->value('max_courts');

        return $limit === null
            ? self::SIGNUP_MAX_COURTS
            : max(1, min(self::SIGNUP_MAX_COURTS, (int) $limit));
    }

    /**
     * @return array{trial_days: int, trial_max_courts: int, booking_hold_minutes: int, max_player_clubs: int, location_change_cooldown_days: int, venue_signups_open: bool, support_email: string, support_phone: string, support_facebook_url: string}
     */
    public static function settings(): array
    {
        return [
            'trial_days' => (int) PlatformSetting::get('trial_days', self::DEFAULTS['trial_days']),
            'trial_max_courts' => self::trialCourtLimit(),
            'booking_hold_minutes' => self::bookingHoldMinutes(),
            'max_player_clubs' => max(1, (int) PlatformSetting::get('max_player_clubs', self::DEFAULTS['max_player_clubs'])),
            'location_change_cooldown_days' => self::locationChangeCooldownDays(),
            'venue_signups_open' => (bool) PlatformSetting::get('venue_signups_open', self::DEFAULTS['venue_signups_open']),
            'support_email' => (string) PlatformSetting::get('support_email', self::DEFAULTS['support_email']),
            'support_phone' => (string) PlatformSetting::get('support_phone', self::DEFAULTS['support_phone']),
            'support_facebook_url' => (string) PlatformSetting::get('support_facebook_url', self::DEFAULTS['support_facebook_url']),
            'google_auth_enabled' => (bool) config('services.google.enabled', false),
        ];
    }

    public static function supportLine(): string
    {
        $settings = self::settings();
        $contacts = array_values(array_filter([
            $settings['support_email'],
            $settings['support_phone'],
        ]));

        $line = $contacts === []
            ? 'Contact CourtFlex support for assistance.'
            : 'Contact CourtFlex support at '.implode(' or ', $contacts).'.';

        if ($settings['support_facebook_url'] !== '') {
            $line .= ' Facebook: '.$settings['support_facebook_url'].'.';
        }

        return $line;
    }

    /**
     * @return array<string, mixed>
     */
    public static function announcement(Announcement $announcement): array
    {
        $creator = $announcement->creator;

        return [
            'id' => (string) $announcement->id,
            'title' => (string) $announcement->title,
            'message' => (string) $announcement->message,
            'audience' => (string) $announcement->audience,
            'tone' => (string) $announcement->tone,
            'starts_at' => $announcement->starts_at->toIso8601String(),
            'ends_at' => $announcement->ends_at?->toIso8601String(),
            'created_by' => [
                'id' => (string) ($creator?->id ?? '0'),
                'name' => (string) ($creator?->name ?? 'Super Admin'),
            ],
            'created_at' => $announcement->created_at->toIso8601String(),
            'status' => self::announcementStatus($announcement),
        ];
    }

    public static function announcementStatus(Announcement $announcement, ?CarbonImmutable $now = null): string
    {
        $now ??= CarbonImmutable::now();

        if ($announcement->ends_at !== null && $announcement->ends_at->lessThanOrEqualTo($now)) {
            return 'ended';
        }

        if ($announcement->starts_at->greaterThan($now)) {
            return 'scheduled';
        }

        return 'live';
    }
}
