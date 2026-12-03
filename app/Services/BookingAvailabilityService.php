<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\Court;
use App\Models\CourtBlockedSchedule;
use App\Models\CourtOperatingHour;
use App\Support\Compat\Contract;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Determines whether a court is available for booking in a given time window.
 *
 * Checks are performed in order: court active status, operating hours,
 * blocked/maintenance schedules, and conflicting active bookings.
 * Operating hours are compared in the facility's wall-clock timezone;
 * blocked schedules and bookings are compared in UTC.
 *
 * @security This service performs read-only checks. Callers must use
 *           lockForUpdate() around the availability check + booking creation
 *           to prevent double-booking under concurrency.
 */
class BookingAvailabilityService
{
    /**
     * Check if a court is available between $startsAt and $endsAt.
     */
    public function isAvailable(Court $court, CarbonInterface|string $startsAt, CarbonInterface|string $endsAt, ?int $excludeBookingId = null, string $timezone = 'UTC'): bool
    {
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

        // 1. Court must be active
        if (! $court->is_active) {
            return false;
        }

        // 2. Check operating hours
        if (! $this->isWithinOperatingHours($court, $start, $end)) {
            return false;
        }

        $utcStart = $start->copy()->utc();
        $utcEnd = $end->copy()->utc();

        // 3. Check blocked schedules
        if ($this->isBlocked($court, $utcStart, $utcEnd)) {
            return false;
        }

        // 4. Check conflicting active bookings
        return ! $this->hasConflictingBooking($court, $utcStart, $utcEnd, $excludeBookingId);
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
        $operatingHour = CourtOperatingHour::where('court_id', $court->id)
            ->where('day_of_week', $dayOfWeek)
            ->first();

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
    public function hasConflictingBooking(Court $court, CarbonInterface $start, CarbonInterface $end, ?int $excludeBookingId = null): bool
    {
        return Booking::where('court_id', $court->id)
            ->whereIn('status', ['pending', 'confirmed'])
            ->when($excludeBookingId !== null, fn ($q) => $q->where('id', '!=', $excludeBookingId))
            ->where(function ($query) use ($start, $end): void {
                $query->where('starts_at', '<', $end)
                    ->where('ends_at', '>', $start);
            })
            ->exists();
    }
}
