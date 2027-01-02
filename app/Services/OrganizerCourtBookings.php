<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\Court;
use App\Models\EventCourtBooking;
use App\Models\OpenPlaySession;
use App\Models\Payment;
use App\Models\Tenant;
use App\Models\Tournament;
use App\Services\OpenPlay\HostingRules;
use App\Support\Compat\Contract;
use App\Support\Compat\NotificationService;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * How an outside organizer gets a venue's courts: with a booking, or by asking.
 *
 * - Their own confirmed booking for the whole time holds the courts at once.
 * - Without one, the event waits for the venue. Until it agrees nothing is
 *   reserved, and the event can't take players or start.
 *
 * Events at outside places use courts of their own. A venue's staff ask its owner
 * before their session goes live; the owner's own sessions never wait. No booking
 * or charge is ever made for the organizer.
 */
class OrganizerCourtBookings
{
    /** Hosts that don't own the courts they play on. */
    private const array OUTSIDE_HOSTS = ['community', 'personal'];

    /** @var array<int, bool> */
    private array $paysOnSite = [];

    public static function isOutsideHost(?string $hostType): bool
    {
        return in_array($hostType, self::OUTSIDE_HOSTS, true);
    }

    /**
     * Why a booking can't be used to host, or null when it can.
     */
    public function problem(Booking $booking): ?string
    {
        if ($booking->status === 'pending') {
            return 'The venue has not confirmed this booking yet.';
        }

        if (! in_array($booking->status, ['confirmed', 'completed'], true)) {
            return 'This booking was cancelled.';
        }

        return $this->isPaymentSettled($booking) ? null : "Pay for this booking first. The venue doesn't take payment on site.";
    }

    /**
     * Paid in full, or the venue lets this player pay on site.
     */
    public function isPaymentSettled(Booking $booking): bool
    {
        $booking->loadMissing(['payments.refunds', 'tenant.venueProfile']);

        $paid = $booking->payments
            ->whereIn('status', ['paid', 'verified'])
            ->sum(fn (Payment $payment): float => (float) $payment->amount - (float) $payment->refunds->sum('amount'));

        if (round((float) $booking->total_amount - $paid, 2) <= 0 || $booking->payment_method === 'pay_at_court') {
            return true;
        }

        return $booking->tenant !== null && $this->takesPaymentOnSite($booking->tenant);
    }

    /**
     * A venue takes payment on site when cash is one of its payment methods, or
     * when it has set up none, as the only way to pay it is then in person.
     */
    private function takesPaymentOnSite(Tenant $venue): bool
    {
        return $this->paysOnSite[$venue->id] ??= (function () use ($venue): bool {
            $channels = Contract::bookingPayments($venue);

            return $channels['pay_at_court'] || ($channels['gcash'] === null && $channels['maya'] === null);
        })();
    }

    /**
     * The organizer's bookings that have not ended, soonest first.
     *
     * @return Collection<int, Booking>
     */
    public function upcoming(int $userId): Collection
    {
        return Booking::query()
            ->with(['court', 'tenant.venueProfile', 'payments.refunds'])
            ->where('user_id', $userId)
            ->whereIn('status', ['pending', 'confirmed'])
            ->where('ends_at', '>', now())
            ->orderBy('starts_at')
            ->orderBy('court_id')
            ->get();
    }

    /**
     * Why the organizer can't host on these courts at this time, or null when
     * their bookings cover every court for the whole event.
     *
     * @param  iterable<int, Court>  $courts
     */
    public function refusal(int $userId, iterable $courts, CarbonInterface $starts, CarbonInterface $ends, string $eventName): ?string
    {
        foreach ($courts as $court) {
            if ($this->covering($userId, (int) $court->id, $starts, $ends) !== null) {
                continue;
            }

            $overlapping = $this->overlapping($userId, (int) $court->id, $starts, $ends);

            if ($overlapping->isEmpty()) {
                return $this->upcoming($userId)->isEmpty()
                    ? "Book a court before creating {$eventName}."
                    : "You have no booking for {$court->name} at that time. Book it first, or choose a court and time you booked.";
            }

            $problem = $overlapping->map(fn (Booking $booking): ?string => $this->problem($booking))->filter()->first();

            return $problem !== null
                ? "Your booking for {$court->name} can't be used yet. {$problem}"
                : "Your booking for {$court->name} doesn't cover the whole time. Book the missing hours, or choose a shorter time.";
        }

        return null;
    }

    /**
     * Ties the event to the bookings it is played on, replacing older ones.
     *
     * @param  iterable<int, Court>  $courts
     */
    public function link(OpenPlaySession|Tournament $event, iterable $courts, int $userId): void
    {
        $bookings = collect($courts)
            ->flatMap(fn (Court $court): Collection => $this->covering($userId, (int) $court->id, $event->starts_at, $event->ends_at) ?? collect());

        foreach ($bookings as $booking) {
            EventCourtBooking::query()->updateOrCreate(
                ['event_type' => EventCourtBooking::typeOf($event), 'event_id' => $event->id, 'booking_id' => $booking->id],
                ['court_id' => $booking->court_id, 'ended_at' => null],
            );
        }

        $this->links($event)
            ->whereNull('ended_at')
            ->whereNotIn('booking_id', $bookings->pluck('id')->all())
            ->update(['ended_at' => now()]);
    }

    /**
     * Decides how the event holds its courts after it was created, moved or
     * given other courts: the organizer's bookings when they cover it all, or a
     * request to the venue. Call it inside the transaction that saved the event.
     *
     * @param  Collection<int, Court>  $courts
     */
    public function settle(OpenPlaySession|Tournament $event, Collection $courts): void
    {
        $userId = $this->organizerId($event);
        $isDraft = $event->getRawOriginal('status') === 'draft';

        if ($this->refusal($userId, $courts, $event->starts_at, $event->ends_at, 'it') === null) {
            $this->link($event, $courts, $userId);
            $this->clearRequest($event);

            return;
        }

        $this->unlink($event);

        // A draft asks the venue when it's published.
        if ($isDraft) {
            $event->update(['court_request_status' => null, 'court_request_reason' => null]);

            return;
        }

        $this->ask($event);
    }

    /** Staff chose the venue's courts, so its owner has to agree. */
    public function settleForStaff(OpenPlaySession $session): void
    {
        $this->unlink($session);

        // A draft asks when it's published.
        if ($session->getRawOriginal('status') !== 'draft') {
            $this->ask($session);
        }
    }

    /** The venue's owner chose the courts, so there is nothing left to agree to. */
    public function settleByOwner(OpenPlaySession $session): void
    {
        $wasWaiting = $session->hasOpenCourtRequest();
        $this->unlink($session);
        $session->update([
            'court_request_status' => null,
            'court_request_reason' => null,
            ...($wasWaiting ? ['status' => 'published', 'status_reason' => null] : []),
        ]);

        if ($wasWaiting && (int) $session->host_id !== (int) Auth::id()) {
            $this->tellDecision($session, null);
        }
    }

    /** Whether the organizer's own bookings hold the event's courts, linking any made since. */
    public function holdsByBooking(OpenPlaySession|Tournament $event): bool
    {
        $courts = $this->courts($event);

        if ($courts->isEmpty() || $this->refusal($this->organizerId($event), $courts, $event->starts_at, $event->ends_at, 'it') !== null) {
            return false;
        }

        $this->link($event, $courts, $this->organizerId($event));

        return true;
    }

    /** Put the event's courts to the venue. Its players keep their places meanwhile. */
    public function ask(OpenPlaySession|Tournament $event): void
    {
        $event->update([
            'court_request_status' => 'pending',
            'court_request_reason' => null,
            ...($event instanceof OpenPlaySession ? ['status' => 'pending_approval', 'status_reason' => null] : []),
        ]);
        $this->tellVenue($event);
    }

    /**
     * The venue agrees to the courts. Two events can ask for the same court; the
     * first one approved gets it.
     *
     * @return Court|null The court something else took meanwhile, when refused.
     */
    public function approve(OpenPlaySession|Tournament $event): ?Court
    {
        return DB::transaction(function () use ($event): ?Court {
            $courts = Court::query()->whereKey($this->courts($event)->modelKeys())->orderBy('id')->lockForUpdate()->get();
            $availability = app(BookingAvailabilityService::class);
            $starts = $event->starts_at->copy()->utc();
            $ends = $event->ends_at->copy()->utc();
            $isSession = $event instanceof OpenPlaySession;

            $taken = $courts->first(fn (Court $court): bool => $availability->isBlocked($court, $starts, $ends)
                || $availability->hasConflictingEvent($court, $starts, $ends, $isSession ? (int) $event->id : null, $isSession ? null : (int) $event->id)
                || $availability->hasConflictingBooking($court, $starts, $ends, null, $this->organizerId($event)));

            if ($taken !== null) {
                return $taken;
            }

            $wasAsked = $event->court_request_status !== null;
            $event->update([
                'court_request_status' => $wasAsked ? 'approved' : null,
                'court_request_reason' => null,
                ...($isSession ? ['status' => 'published', 'status_reason' => null] : []),
            ]);

            if ($wasAsked || $isSession) {
                $this->tellDecision($event, null);
            }

            return null;
        });
    }

    public function decline(OpenPlaySession|Tournament $event, string $reason): void
    {
        $event->update([
            // Booked courts were never asked for; only the session was turned down.
            ...($event->court_request_status === null ? [] : ['court_request_status' => 'declined', 'court_request_reason' => $reason]),
            ...($event instanceof OpenPlaySession ? ['status' => 'rejected', 'status_reason' => $reason] : []),
        ]);
        $this->tellDecision($event, $reason);
    }

    /** Nobody answered before the session was due to start, so the request closes. */
    public function expire(OpenPlaySession $session): void
    {
        $this->decline($session, "The venue didn't answer before the start time.");
    }

    /** The event holds its courts another way now, so nobody has to agree. */
    public function clearRequest(OpenPlaySession|Tournament $event): void
    {
        // One the venue turned down is open again too, once it has other courts.
        $wasWaiting = $event instanceof OpenPlaySession
            && in_array($event->getRawOriginal('status'), ['pending_approval', 'rejected'], true);
        $event->update([
            'court_request_status' => null,
            'court_request_reason' => null,
            // The venue may still want to approve every outside session itself.
            ...($wasWaiting ? [
                'status' => $event->isExternal() || ! $this->approvesEverySession($event) ? 'published' : 'pending_approval',
                'status_reason' => null,
            ] : []),
        ]);
    }

    private function approvesEverySession(OpenPlaySession $session): bool
    {
        return (bool) (Contract::settings($session->tenant?->venueProfile)['require_open_play_approval'] ?? false);
    }

    /** The event is played on other courts than the ones booked for it. */
    public function unlink(OpenPlaySession|Tournament $event): void
    {
        $this->links($event)->delete();
    }

    /** Whether the event has no courts it can count on, so it can't take players or start. */
    public function isMissingCourts(OpenPlaySession|Tournament $event): bool
    {
        return $event->hasOpenCourtRequest() || $this->lostItsBooking($event);
    }

    /**
     * Whether the event lost a booking it depends on. Events without a booking
     * have none, so nothing can go missing.
     */
    public function lostItsBooking(OpenPlaySession|Tournament $event): bool
    {
        if (! $this->links($event)->exists()) {
            return false;
        }

        $userId = $this->organizerId($event);
        $courts = $this->courts($event);
        $isCovered = $courts->isNotEmpty() && $courts->every(
            fn (Court $court): bool => $this->covering($userId, (int) $court->id, $event->starts_at, $event->ends_at) !== null,
        );

        if ($isCovered) {
            // The organizer may have booked again since, so follow the new bookings.
            $this->link($event, $courts, $userId);
        }

        return ! $isCovered;
    }

    /** What the organizer reads when an event has lost its booking. */
    public function missingMessage(OpenPlaySession|Tournament $event): string
    {
        $noun = $event instanceof Tournament ? 'tournament' : 'session';

        if ($event->court_request_status === 'pending') {
            return "This {$noun} is waiting for the venue to approve its courts.";
        }

        if ($event->court_request_status === 'declined') {
            return "The venue turned down the courts for this {$noun}. Choose another time or venue.";
        }

        return "This {$noun} no longer has a booking for all of its courts. Book them again for the same time, or change the {$noun}.";
    }

    /**
     * A booking was cancelled, moved, given to someone else or confirmed.
     */
    public function bookingChanged(Booking $booking): void
    {
        $links = EventCourtBooking::query()->where('booking_id', $booking->id)->whereNull('ended_at')->get();

        foreach ($links as $link) {
            $event = $link->event();

            if ($event === null || $this->isOver($event) || ! $this->lostItsBooking($event)) {
                continue;
            }

            // Its court goes back to the venue. Other bookings the organizer has
            // for that court still keep their own hours.
            $this->links($event)->where('court_id', $link->court_id)->whereNull('ended_at')->update(['ended_at' => now()]);
            $this->tellOrganizer($event, $booking);
        }

        if ($booking->status === 'confirmed' && $booking->user_id !== null) {
            $this->restore($booking);
            $this->endWaits($booking);
        }
    }

    /** Booking the courts ends the wait for an event that asked for them. */
    private function endWaits(Booking $booking): void
    {
        $sessions = OpenPlaySession::query()->where('host_id', $booking->user_id);
        $tournaments = Tournament::query()->where('organizer_id', $booking->user_id);

        foreach ([$sessions, $tournaments] as $events) {
            $events->where('court_request_status', 'pending')
                ->where('tenant_id', $booking->tenant_id)
                ->where('starts_at', '<', $booking->ends_at)
                ->where('ends_at', '>', $booking->starts_at)
                ->get()
                ->each(function (OpenPlaySession|Tournament $event) use ($booking): void {
                    $courts = $this->courts($event);

                    if ($this->refusal((int) $booking->user_id, $courts, $event->starts_at, $event->ends_at, 'it') === null) {
                        $this->link($event, $courts, (int) $booking->user_id);
                        $this->clearRequest($event);
                    }
                });
        }
    }

    /**
     * A new booking can bring back an event that lost its old one.
     */
    private function restore(Booking $booking): void
    {
        EventCourtBooking::query()
            ->where('court_id', $booking->court_id)
            ->whereNotNull('ended_at')
            ->whereHas('booking', fn (Builder $query) => $query->where('ends_at', '>', now()))
            ->get()
            ->unique(fn (EventCourtBooking $link): string => "{$link->event_type}:{$link->event_id}")
            ->each(function (EventCourtBooking $link) use ($booking): void {
                $event = $link->event();

                if ($event !== null && ! $this->isOver($event) && $this->organizerId($event) === (int) $booking->user_id) {
                    $this->lostItsBooking($event);
                }
            });
    }

    /**
     * Usable bookings that together cover the court for the whole time, or null.
     *
     * @return Collection<int, Booking>|null
     */
    private function covering(int $userId, int $courtId, CarbonInterface $starts, CarbonInterface $ends): ?Collection
    {
        $covered = $starts->copy()->utc();
        $until = $ends->copy()->utc();
        $used = Booking::query()->getModel()->newCollection();

        foreach ($this->overlapping($userId, $courtId, $starts, $ends) as $booking) {
            if ($this->problem($booking) !== null || $booking->starts_at->greaterThan($covered)) {
                continue;
            }

            if ($booking->ends_at->greaterThan($covered)) {
                $covered = $booking->ends_at->copy();
                $used->push($booking);
            }
        }

        return $covered->greaterThanOrEqualTo($until) ? $used : null;
    }

    /**
     * @return Collection<int, Booking>
     */
    private function overlapping(int $userId, int $courtId, CarbonInterface $starts, CarbonInterface $ends): Collection
    {
        return Booking::query()
            ->with(['payments.refunds', 'tenant.venueProfile'])
            ->where('user_id', $userId)
            ->where('court_id', $courtId)
            ->whereIn('status', ['pending', 'confirmed', 'completed'])
            ->where('starts_at', '<', $ends->copy()->utc())
            ->where('ends_at', '>', $starts->copy()->utc())
            ->orderBy('starts_at')
            ->get();
    }

    private function links(OpenPlaySession|Tournament $event): Builder
    {
        return EventCourtBooking::query()
            ->where('event_type', EventCourtBooking::typeOf($event))
            ->where('event_id', $event->id);
    }

    private function organizerId(OpenPlaySession|Tournament $event): int
    {
        return (int) ($event instanceof Tournament ? $event->organizer_id : $event->host_id);
    }

    /**
     * @return Collection<int, Court>
     */
    private function courts(OpenPlaySession|Tournament $event): Collection
    {
        if ($event instanceof Tournament) {
            return Court::query()->whereIn('id', array_map('intval', $event->court_ids ?? []))->get();
        }

        $courts = $event->courts()->get();

        return $courts->isNotEmpty() ? $courts : Court::query()->whereKey($event->court_id)->get();
    }

    private function isOver(OpenPlaySession|Tournament $event): bool
    {
        return in_array((string) $event->getRawOriginal('status'), ['completed', 'cancelled', 'rejected'], true)
            || ($event->ends_at !== null && $event->ends_at->isPast());
    }

    /** Whoever can decide is told, except the person who sent it. */
    public function tellVenue(OpenPlaySession|Tournament $event): void
    {
        $venue = Tenant::query()->find($event->tenant_id);

        if ($venue === null) {
            return;
        }

        $isTournament = $event instanceof Tournament;
        $name = (string) ($isTournament ? $event->name : $event->title);
        $courts = $this->courts($event)->pluck('name')->implode(', ');
        $timezone = $venue->venueProfile?->timezone ?: 'Asia/Manila';
        $when = $event->starts_at->copy()->setTimezone($timezone)->format('M j, g:i A').' to '
            .$event->ends_at->copy()->setTimezone($timezone)->format('g:i A');
        $path = $isTournament ? "tournaments/{$event->slug}" : "open-play/{$event->id}";
        // Asking again for another time is news; saving twice isn't.
        $request = EventCourtBooking::typeOf($event).":{$event->id}:".sha1("{$event->starts_at}{$event->ends_at}{$courts}");

        $isBooked = ! $isTournament && $event->court_request_status === null;

        foreach ($this->deciders($event) as $person) {
            if ($person->user_id === (int) Auth::id()) {
                continue;
            }

            NotificationService::notifyOnce(
                "court-request:{$request}",
                $person->user_id,
                $isTournament ? 'tournaments' : 'clubs',
                'court_request',
                $isBooked ? "{$name} needs your approval" : "{$name} asks for your courts",
                $isBooked
                    ? "{$courts}, {$when}. The host already booked these courts."
                    : "{$courts}, {$when}. The courts stay open to other bookings until you approve.",
                "/{$person->account}/v/{$venue->slug}/{$path}",
            );
        }
    }

    /** The host cancelled or deleted a session that was still waiting. */
    public function tellWithdrawn(OpenPlaySession $session): void
    {
        $slug = $session->tenant?->slug;

        foreach ($slug === null ? [] : $this->deciders($session) as $person) {
            if ($person->user_id === (int) Auth::id()) {
                continue;
            }

            NotificationService::notifyOnce(
                "court-request-withdrawn:{$session->id}",
                $person->user_id,
                'clubs',
                'court_request_withdrawn',
                "{$session->title}: request withdrawn",
                'The host cancelled it, so there is nothing to approve.',
                "/{$person->account}/v/{$slug}/open-play",
            );
        }
    }

    /** A day before the start, once, to whoever still has to answer. */
    public function remindVenue(OpenPlaySession $session): int
    {
        $slug = $session->tenant?->slug;
        $sent = 0;

        foreach ($slug === null ? [] : $this->deciders($session) as $person) {
            $sent += NotificationService::notifyOnce(
                "court-request-reminder:{$session->id}:".$session->starts_at->getTimestamp(),
                $person->user_id,
                'clubs',
                'court_request_reminder',
                "{$session->title} is still waiting",
                'It starts '.$session->starts_at->copy()->setTimezone($session->tenant?->venueProfile?->timezone ?: 'Asia/Manila')->format('D, M j · g:i A')
                    .'. Approve it or turn it down so the host can plan.',
                "/{$person->account}/v/{$slug}/open-play/{$session->id}",
            )?->wasRecentlyCreated ? 1 : 0;
        }

        return $sent;
    }

    /**
     * @return Collection<int, object{user_id: int, account: string, role: string}>
     */
    private function deciders(OpenPlaySession|Tournament $event): Collection
    {
        if ($event instanceof OpenPlaySession) {
            return app(HostingRules::class)->approvers($event);
        }

        return DB::table('tenant_users')
            ->join('roles', 'roles.id', '=', 'tenant_users.role_id')
            ->where('tenant_users.tenant_id', $event->tenant_id)
            ->where('tenant_users.status', 'active')
            ->where(fn ($query) => $query
                ->where('roles.name', 'owner')
                ->orWhere(fn ($staff) => $staff->where('roles.name', 'staff')->where('tenant_users.staff_role', 'manager')))
            ->get(['tenant_users.user_id', 'roles.name', 'tenant_users.staff_role'])
            ->map(fn (object $row): object => (object) [
                'user_id' => (int) $row->user_id,
                'account' => (string) $row->name,
                'role' => (string) ($row->staff_role ?? $row->name),
            ]);
    }

    /** Venue staff open their session in the venue's portal; everyone else in the player app. */
    private function hostLink(OpenPlaySession $session): string
    {
        $role = self::isOutsideHost($session->organizer_type)
            ? null
            : app(HostingRules::class)->roleAt((int) $session->host_id, (int) $session->tenant_id);

        return $role === null
            ? $session->publicPath()
            : '/'.($role === 'owner' ? 'owner' : 'staff')."/v/{$session->tenant?->slug}/open-play/{$session->id}";
    }

    private function tellDecision(OpenPlaySession|Tournament $event, ?string $reason): void
    {
        $isTournament = $event instanceof Tournament;
        $name = (string) ($isTournament ? $event->name : $event->title);

        NotificationService::notifyOnce(
            'court-decision:'.EventCourtBooking::typeOf($event).":{$event->id}:".($reason === null ? 'approved' : 'declined').':'
                .$event->starts_at->getTimestamp().':'.($event->updated_at?->getTimestamp() ?? 0),
            $this->organizerId($event),
            $isTournament ? 'tournaments' : 'clubs',
            'court_request_decided',
            $reason === null ? "{$name}: courts approved" : "{$name}: courts turned down",
            $reason === null ? 'The venue approved your courts. Players can register now.' : $reason,
            $isTournament ? "/organizer/tournaments/{$event->slug}" : $this->hostLink($event),
        );
    }

    private function tellOrganizer(OpenPlaySession|Tournament $event, Booking $booking): void
    {
        $isTournament = $event instanceof Tournament;
        $name = (string) ($isTournament ? $event->name : $event->title);
        $court = $booking->court?->name ?? 'A court';
        $change = in_array($booking->status, ['confirmed', 'pending'], true) && $booking->exists ? 'changed' : 'cancelled';

        NotificationService::notifyOnce(
            "event-booking:{$booking->id}:".EventCourtBooking::typeOf($event).":{$event->id}:".($booking->updated_at?->getTimestamp() ?? 0),
            $this->organizerId($event),
            $isTournament ? 'tournaments' : 'clubs',
            'event_booking_lost',
            "{$name} needs a court",
            "Your booking for {$court} was {$change}. Book it again for the same time, or change {$name}. Until then it can't take players or start.",
            $isTournament ? "/organizer/tournaments/{$event->slug}" : $event->publicPath(),
        );
    }
}
