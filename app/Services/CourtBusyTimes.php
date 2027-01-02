<?php

namespace App\Services;

use Carbon\CarbonInterface;

/**
 * When a few courts are taken, read once for a whole day so a grid of times
 * can be checked without asking the database for each one. Made by
 * BookingAvailabilityService::busyTimes(), for showing times only: saving a
 * booking always checks the database again.
 */
final readonly class CourtBusyTimes
{
    /**
     * @param  array<int, list<array{0: CarbonInterface, 1: CarbonInterface}>>  $blocked  Closures by court id.
     * @param  array<int, list<array{0: CarbonInterface, 1: CarbonInterface}>>  $taken  Bookings and events by court id.
     */
    public function __construct(private array $blocked, private array $taken) {}

    public function isBlocked(int $courtId, CarbonInterface $start, CarbonInterface $end): bool
    {
        return $this->overlaps($this->blocked[$courtId] ?? [], $start, $end);
    }

    public function isTaken(int $courtId, CarbonInterface $start, CarbonInterface $end): bool
    {
        return $this->overlaps($this->taken[$courtId] ?? [], $start, $end);
    }

    /**
     * @param  list<array{0: CarbonInterface, 1: CarbonInterface}>  $times
     */
    private function overlaps(array $times, CarbonInterface $start, CarbonInterface $end): bool
    {
        return array_any($times, fn (array $time): bool => $time[0]->lessThan($end) && $time[1]->greaterThan($start));
    }
}
