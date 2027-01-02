<?php

namespace App\Console\Commands;

use App\Models\Booking;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Models\TenantSubscription;
use App\Models\TournamentParticipant;
use App\Services\Mail\AccountEmails;
use App\Services\OrganizerCourtBookings;
use App\Support\Compat\NotificationService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Reminders a day ahead: court bookings, open play, tournaments, open play
 * still waiting for a venue's answer, and trials that are about to end. Runs
 * every hour; each reminder goes out once, however often it runs. Booking and
 * event reminders are app notices that are emailed to people who switched email
 * on for them.
 */
class SendRemindersCommand extends Command
{
    protected $signature = 'notifications:send-reminders';

    protected $description = 'Send booking, event and trial-ending reminders, once each';

    /** Not for something about to start: a reminder needs time to be useful. */
    private const MIN_HOURS_AHEAD = 2;

    private const MAX_HOURS_AHEAD = 24;

    private const TRIAL_DAYS_AHEAD = 3;

    public function handle(AccountEmails $emails, OrganizerCourtBookings $courtBookings): int
    {
        $from = now()->addHours(self::MIN_HOURS_AHEAD);
        $to = now()->addHours(self::MAX_HOURS_AHEAD);
        $sent = 0;

        Booking::query()
            ->with(['court', 'tenant'])
            ->whereNotNull('user_id')
            ->whereIn('status', ['confirmed', 'paid'])
            ->whereBetween('starts_at', [$from, $to])
            ->each(function (Booking $booking) use (&$sent): void {
                $sent += $this->notice(
                    "booking.reminder:{$booking->id}",
                    (int) $booking->user_id,
                    'bookings',
                    'booking_reminder',
                    'Your court booking is coming up',
                    ($booking->court?->name ?? 'Your court').' at '.($booking->tenant?->name ?? 'the venue').', '.self::when($booking->starts_at).'.',
                    $booking->publicPath(),
                );
            });

        OpenPlayParticipant::query()
            ->with('session')
            ->whereIn('status', ['registered', 'checked_in'])
            ->whereHas('session', fn ($q) => $q->whereBetween('starts_at', [$from, $to])->whereNotIn('status', ['cancelled', 'rejected', 'draft']))
            ->each(function (OpenPlayParticipant $entry) use (&$sent): void {
                $sent += $this->notice(
                    "open-play.reminder:{$entry->open_play_session_id}:{$entry->user_id}",
                    (int) $entry->user_id,
                    'clubs',
                    'open_play_reminder',
                    'Open play is coming up',
                    ($entry->session?->title ?? 'Your session').' starts '.self::when($entry->session?->starts_at).'.',
                    $entry->session->publicPath(),
                );
            });

        OpenPlaySession::query()
            ->with('tenant.venueProfile')
            ->where('status', 'pending_approval')
            // Requests that lapsed long ago stay as they are, without a late notice.
            ->whereBetween('starts_at', [now()->subDays(2), $to])
            ->eachById(function (OpenPlaySession $session) use ($courtBookings, &$sent): void {
                $session->starts_at->isPast()
                    ? $courtBookings->expire($session)
                    : $sent += $courtBookings->remindVenue($session);
            });

        TournamentParticipant::query()
            ->with('tournament')
            ->where(fn ($q) => $q->whereNull('status')->orWhereNotIn('status', ['withdrawn', 'cancelled']))
            ->whereHas('tournament', fn ($q) => $q->whereBetween('starts_at', [$from, $to])->where('status', '!=', 'cancelled'))
            ->each(function (TournamentParticipant $entry) use (&$sent): void {
                foreach (array_filter([$entry->user_id, $entry->partner_id]) as $userId) {
                    $sent += $this->notice(
                        "tournament.reminder:{$entry->tournament_id}:{$userId}",
                        (int) $userId,
                        'tournaments',
                        'tournament_reminder',
                        'Your tournament is coming up',
                        ($entry->tournament?->name ?? 'Your tournament').' starts '.self::when($entry->tournament?->starts_at).'.',
                        '/tournaments/'.($entry->tournament?->slug ?? $entry->tournament_id),
                    );
                }
            });

        TenantSubscription::query()
            ->with(['tenant', 'plan'])
            ->where('status', 'trialing')
            ->whereBetween('trial_ends_at', [now(), now()->addDays(self::TRIAL_DAYS_AHEAD)])
            ->each(function (TenantSubscription $subscription) use ($emails, &$sent): void {
                $emails->trialEnding($subscription);
                $sent++;
            });

        $this->info("Checked reminders; {$sent} new.");

        return self::SUCCESS;
    }

    private function notice(string $key, int $userId, string $category, string $type, string $title, string $body, string $link): int
    {
        return NotificationService::notifyOnce($key, $userId, $category, $type, $title, $body, $link)?->wasRecentlyCreated ? 1 : 0;
    }

    private static function when(?Carbon $at): string
    {
        return $at === null ? 'soon' : $at->copy()->setTimezone('Asia/Manila')->format('D, M j · g:i A');
    }
}
