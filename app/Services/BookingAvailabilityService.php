<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\Court;
use App\Models\CourtBlockedSchedule;
use App\Models\CourtOperatingHour;
use App\Models\EventCourtBooking;
use App\Models\OpenPlaySession;
use App\Models\Tournament;
use App\Support\Compat\Contract;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Determines whether a court is available for booking in a given time window.
 *
 * Checks are performed in order: court active status, operating hours,
 * blocked/maintenance schedules, open play sessions and venue tournaments,
 * and conflicting active bookings.
 * Operating hours are compared in the facility's wall-clock timezone;
 * blocked schedules and bookings are compared in UTC.
 *
 * @security This service performs read-only checks. Callers must use
 *           lockForUpdate() around the availability check + booking creation
 *           to prevent double-booking under concurrency.
 */
class BookingAvailabilityService
{
    /** Stored session statuses that don't keep a court. */
    private const array SESSIONS_WITHOUT_COURT = ['draft', 'pending_approval', 'completed', 'cancelled', 'rejected'];

    /** Stored tournament statuses that don't keep a court. */
    private const array TOURNAMENTS_WITHOUT_COURT = ['completed', 'cancelled'];

    /** Stored booking statuses that keep a court. */
    private const array BOOKINGS_WITH_COURT = ['pending', 'confirmed'];

    /**
     * Check if a court is available between $startsAt and $endsAt.
     *
     * An organizer passes $ownerId so their own confirmed booking of the court
     * doesn't stand in the way of the event they booked it for. A page that
     * shows many times passes $busy, read once with busyTimes(); it counts every
     * booking and event, so it doesn't go with the exclusions or $ownerId.
     */
    public function isAvailable(
        Court $court,
        CarbonInterface|string $startsAt,
        CarbonInterface|string $endsAt,
        ?int $excludeBookingId = null,
        string $timezone = 'UTC',
        ?int $excludeSessionId = null,
        ?int $ownerId = null,
        ?CourtBusyTimes $busy = null,
    ): bool {
        // Opening hours are stored as the club's wall-clock time ("06:00"), while
        // bookings and closures are stored in UTC. Read the hours in the club's zone,
        // then compare real instants for the blocks and bookings.
        $start = $startsAt instanceof CarbonInterface
            ? $startsAt->copy()->setTimezone($timezone)
            : Carbon::parse($startsAt, $timezone);
        $end = $endsAt instanceof CarbonInterface
            ? $endsAt->copy()->setTimezone($timezone)
            : Carbon::parse($endsAt, $timezone);

        if ($end->lessThanOrEqualTo($start)) {
            return false;
        }

        // 1. Court must be active, and a venue's: an event's own court isn't for booking
        if (! $court->is_active || $court->event_type !== null) {
            return false;
        }

        // 2. Check operating hours
        if (! $this->isWithinOperatingHours($court, $start, $end)) {
            return false;
        }

        $utcStart = $start->copy()->utc();
        $utcEnd = $end->copy()->utc();

        if ($busy !== null) {
            return ! $busy->isBlocked($court->id, $utcStart, $utcEnd) && ! $busy->isTaken($court->id, $utcStart, $utcEnd);
        }

        // 3. Check blocked schedules
        if ($this->isBlocked($court, $utcStart, $utcEnd)) {
            return false;
        }

        // 4. Check open play sessions and tournaments on this court
        if ($this->hasConflictingEvent($court, $utcStart, $utcEnd, $excludeSessionId)) {
            return false;
        }

        // 5. Check conflicting active bookings
        return ! $this->hasConflictingBooking($court, $utcStart, $utcEnd, $excludeBookingId, $ownerId);
    }

    /**
     * Everything that takes these courts between two moments, by the same rules
     * as the checks below, in a fixed number of queries.
     *
     * @param  Collection<int, Court>  $courts
     */
    public function busyTimes(Collection $courts, CarbonInterface $from, CarbonInterface $to): CourtBusyTimes
    {
        $courtIds = $courts->modelKeys();
        $start = $from->copy()->utc();
        $end = $to->copy()->utc();
        $blocked = [];
        $taken = [];

        foreach (CourtBlockedSchedule::query()->whereIn('court_id', $courtIds)->where('starts_at', '<', $end)->where('ends_at', '>', $start)->get(['court_id', 'starts_at', 'ends_at']) as $closure) {
            $blocked[$closure->court_id][] = [$closure->starts_at, $closure->ends_at];
        }

        foreach (Booking::query()->whereIn('court_id', $courtIds)->whereIn('status', self::BOOKINGS_WITH_COURT)->where('starts_at', '<', $end)->where('ends_at', '>', $start)->get(['court_id', 'starts_at', 'ends_at']) as $booking) {
            $taken[$booking->court_id][] = [$booking->starts_at, $booking->ends_at];
        }

        $sessions = OpenPlaySession::query()
            ->whereNotIn('status', self::SESSIONS_WITHOUT_COURT)
            ->where('starts_at', '<', $end)
            ->where('ends_at', '>', $start)
            ->where(fn ($query) => $query
                ->whereIn('court_id', $courtIds)
                ->orWhereHas('courts', fn ($sessionCourts) => $sessionCourts->whereKey($courtIds)))
            ->with('courts:courts.id')
            ->get(['id', 'court_id', 'starts_at', 'ends_at']);
        $links = $this->bookingLinksFor(EventCourtBooking::OPEN_PLAY, $sessions->modelKeys());

        foreach ($sessions as $session) {
            $played = $links->get($session->id);

            foreach ($courts as $court) {
                $listed = (int) $session->court_id === (int) $court->id || $session->courts->contains($court->id);

                if ($listed && ($played === null || $this->stillHolds($played, $court))) {
                    $taken[$court->id][] = [$session->starts_at, $session->ends_at];
                }
            }
        }

        $venueIds = $courts->pluck('tenant_id')->unique()->values()->all();
        $tournaments = Tournament::query()
            ->whereNotIn('status', self::TOURNAMENTS_WITHOUT_COURT)
            ->where(fn ($query) => $query->whereIn('venue_id', $venueIds)->orWhereIn('tenant_id', $venueIds))
            ->where('starts_at', '<', $end)
            ->where('ends_at', '>', $start)
            ->get(['id', 'venue_id', 'tenant_id', 'host_type', 'court_request_status', 'court_ids', 'starts_at', 'ends_at']);
        $links = $this->bookingLinksFor(EventCourtBooking::TOURNAMENT, $tournaments->modelKeys());

        foreach ($tournaments as $tournament) {
            $holds = in_array($tournament->host_type, [null, 'venue'], true) || $tournament->court_request_status === 'approved';
            $listed = array_map('intval', $tournament->court_ids ?? []);

            foreach ($courts as $court) {
                $atVenue = in_array((int) $court->tenant_id, [(int) $tournament->venue_id, (int) $tournament->tenant_id], true);

                if ($atVenue && in_array((int) $court->id, $listed, true)
                    && ($holds || $this->stillHolds($links->get($tournament->id), $court))) {
                    $taken[$court->id][] = [$tournament->starts_at, $tournament->ends_at];
                }
            }
        }

        return new CourtBusyTimes($blocked, $taken);
    }

    /**
     * @param  list<int>  $eventIds
     * @return Collection<int, Collection<int, EventCourtBooking>>
     */
    private function bookingLinksFor(string $eventType, array $eventIds): Collection
    {
        if ($eventIds === []) {
            return collect();
        }

        return EventCourtBooking::query()
            ->where('event_type', $eventType)
            ->whereIn('event_id', $eventIds)
            ->get(['event_id', 'court_id', 'ended_at'])
            ->groupBy('event_id');
    }

    /**
     * @param  Collection<int, EventCourtBooking>|null  $links
     */
    private function stillHolds(?Collection $links, Court $court): bool
    {
        return $links?->contains(fn (EventCourtBooking $link): bool => (int) $link->court_id === (int) $court->id && $link->ended_at === null) ?? false;
    }

    /**
     * Check if a session or a tournament already uses the court. An outside
     * organizer's event uses it for as long as the booking it is played on lasts,
     * so one booking can't hold two events at the same time.
     */
    public function hasConflictingEvent(
        Court $court,
        CarbonInterface $start,
        CarbonInterface $end,
        ?int $excludeSessionId = null,
        ?int $excludeTournamentId = null,
    ): bool {
        $utcStart = $start->copy()->utc();
        $utcEnd = $end->copy()->utc();

        $sessionExists = OpenPlaySession::query()
            ->whereNotIn('status', self::SESSIONS_WITHOUT_COURT)
            ->when($excludeSessionId !== null, fn ($query) => $query->whereKeyNot($excludeSessionId))
            ->where('starts_at', '<', $utcEnd)
            ->where('ends_at', '>', $utcStart)
            ->where(fn ($query) => $query
                ->where('court_id', $court->id)
                ->orWhereHas('courts', fn ($courts) => $courts->whereKey($court->id)))
            // A session played on a booking lets the court go with that booking.
            ->where(fn ($query) => $query
                ->whereNotExists(fn ($links) => $this->bookingLinks($links, EventCourtBooking::OPEN_PLAY, 'open_play_sessions.id'))
                ->orWhereExists(fn ($links) => $this->bookingLinks($links, EventCourtBooking::OPEN_PLAY, 'open_play_sessions.id')
                    ->where('court_id', $court->id)
                    ->whereNull('ended_at')))
            ->exists();

        if ($sessionExists) {
            return true;
        }

        // Older rows store the court ids as strings and newer ones as numbers,
        // so compare them here instead of in the database.
        return Tournament::query()
            ->whereNotIn('status', self::TOURNAMENTS_WITHOUT_COURT)
            ->when($excludeTournamentId !== null, fn ($query) => $query->whereKeyNot($excludeTournamentId))
            ->where(fn ($query) => $query
                ->whereNull('host_type')
                ->orWhere('host_type', 'venue')
                // An outside organizer holds the courts once the venue agrees.
                ->orWhere('court_request_status', 'approved')
                ->orWhereExists(fn ($links) => $this->bookingLinks($links, EventCourtBooking::TOURNAMENT, 'tournaments.id')
                    ->where('court_id', $court->id)
                    ->whereNull('ended_at')))
            ->where(fn ($query) => $query->where('venue_id', $court->tenant_id)->orWhere('tenant_id', $court->tenant_id))
            ->where('starts_at', '<', $utcEnd)
            ->where('ends_at', '>', $utcStart)
            ->get(['id', 'court_ids'])
            ->contains(fn (Tournament $tournament): bool => in_array(
                (int) $court->id,
                array_map('intval', $tournament->court_ids ?? []),
                true,
            ));
    }

    private function bookingLinks(QueryBuilder $query, string $eventType, string $eventIdColumn): QueryBuilder
    {
        return $query->selectRaw('1')
            ->from('event_court_bookings')
            ->where('event_type', $eventType)
            ->whereColumn('event_id', $eventIdColumn);
    }

    /**
     * Whether a user's own confirmed bookings cover the whole time on a court.
     */
    public function isBookedBy(int $userId, Court $court, CarbonInterface $start, CarbonInterface $end): bool
    {
        $covered = $start->copy()->utc();
        $until = $end->copy()->utc();

        $bookings = Booking::query()
            ->where('court_id', $court->id)
            ->where('user_id', $userId)
            ->where('status', 'confirmed')
            ->where('starts_at', '<', $until)
            ->where('ends_at', '>', $covered)
            ->orderBy('starts_at')
            ->get(['starts_at', 'ends_at']);

        foreach ($bookings as $booking) {
            if ($booking->starts_at->greaterThan($covered)) {
                return false;
            }

            if ($booking->ends_at->greaterThan($covered)) {
                $covered = $booking->ends_at->copy();
            }
        }

        return $covered->greaterThanOrEqualTo($until);
    }

    /**
     * Verify if the given window falls strictly within court operating hours.
     */
    public function isWithinOperatingHours(Court $court, CarbonInterface $start, CarbonInterface $end): bool
    {
        if ($end->lessThanOrEqualTo($start)) {
            return false;
        }

        // The stored hours are the club's wall clock, so build them in the zone the
        // caller handed us rather than the app's default (UTC).
        $zone = $start->getTimezone();
        $from = $start->copy()->setTimezone($zone);
        $to = $end->copy()->setTimezone($zone);

        // A day that closes after midnight runs into the next date, so the start
        // can belong to yesterday's hours (2 AM inside a 6 AM-3 AM day) or today's.
        foreach ([$from->copy()->subDay(), $from] as $day) {
            $window = $this->dayWindow($court, $day->toDateString(), (int) $day->dayOfWeek, $zone);

            if ($window === null || $from->lessThan($window[0]) || $from->greaterThanOrEqualTo($window[1])) {
                continue;
            }

            if ($to->lessThanOrEqualTo($window[1])) {
                return true;
            }

            // The booking runs past this day's close. That is allowed only when the
            // next day opens exactly then, so the court is never closed in between.
            $nextDay = $day->copy()->addDay();
            $next = $this->dayWindow($court, $nextDay->toDateString(), (int) $nextDay->dayOfWeek, $zone);

            return $next !== null && $next[0]->equalTo($window[1]) && $to->lessThanOrEqualTo($next[1]);
        }

        return false;
    }

    /**
     * The open and close instants for one date, or null when the court is closed
     * that day. A court with no stored row is open all day, as before.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}|null
     */
    private function dayWindow(Court $court, string $date, int $dayOfWeek, string $zone): ?array
    {
        $operatingHour = $court->relationLoaded('operatingHours')
            ? $court->operatingHours->firstWhere('day_of_week', $dayOfWeek)
            : CourtOperatingHour::where('court_id', $court->id)->where('day_of_week', $dayOfWeek)->first();

        if (! $operatingHour) {
            return Contract::hoursWindow($date, '00:00', '24:00', $zone);
        }

        if ($operatingHour->is_closed) {
            return null;
        }

        return Contract::hoursWindow($date, (string) $operatingHour->open_time, (string) $operatingHour->close_time, $zone);
    }

    /**
     * Check if court has a blocked schedule during this time.
     */
    public function isBlocked(Court $court, CarbonInterface $start, CarbonInterface $end): bool
    {
        return CourtBlockedSchedule::where('court_id', $court->id)
            ->where(function ($query) use ($start, $end): void {
                $query->where(function ($q) use ($start, $end): void {
                    $q->where('starts_at', '<', $end)
                        ->where('ends_at', '>', $start);
                });
            })
            ->exists();
    }

    /**
     * Check if there are overlapping active bookings.
     */
    public function hasConflictingBooking(
        Court $court,
        CarbonInterface $start,
        CarbonInterface $end,
        ?int $excludeBookingId = null,
        ?int $ownerId = null,
    ): bool {
        return Booking::where('court_id', $court->id)
            ->whereIn('status', self::BOOKINGS_WITH_COURT)
            ->when($excludeBookingId !== null, fn ($q) => $q->where('id', '!=', $excludeBookingId))
            ->when($ownerId !== null, fn ($q) => $q->where(fn ($others) => $others
                ->whereNull('user_id')
                ->orWhere('user_id', '!=', $ownerId)
                ->orWhere('status', '!=', 'confirmed')))
            ->where(function ($query) use ($start, $end): void {
                $query->where('starts_at', '<', $end)
                    ->where('ends_at', '>', $start);
            })
            ->exists();
    }
}
