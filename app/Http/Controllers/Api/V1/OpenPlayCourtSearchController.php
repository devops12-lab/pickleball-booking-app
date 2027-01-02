<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\OpenPlay\SearchOpenCourtsRequest;
use App\Http\Traits\ApiResponse;
use App\Models\Booking;
use App\Models\Court;
use App\Models\Tenant;
use App\Services\BookingAvailabilityService;
use App\Services\OpenPlay\HostingRules;
use App\Services\OrganizerCourtBookings;
use App\Support\Compat\Contract;
use App\Support\Compat\PlayerBookingView;
use App\Support\Events\EventFilters;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;

/**
 * Courts someone can host open play on: free for the whole time, at venues that
 * take outside sessions. Nearest first when the search has a location, which is
 * used for this answer only and never saved.
 */
class OpenPlayCourtSearchController extends Controller
{
    use ApiResponse;

    private const int PER_PAGE = 10;

    public function __construct(
        private readonly BookingAvailabilityService $availability,
        private readonly OrganizerCourtBookings $courtBookings,
        private readonly HostingRules $hosting,
    ) {}

    public function __invoke(SearchOpenCourtsRequest $request): JsonResponse
    {
        $input = $request->validated();
        $userId = (int) $request->user()->id;
        $starts = CarbonImmutable::parse($input['starts_at']);
        $ends = CarbonImmutable::parse($input['ends_at']);
        $page = (int) ($input['page'] ?? 1);
        $skip = ($page - 1) * self::PER_PAGE;
        $booked = $this->bookedCourtIds($userId, $starts, $ends);
        $found = [];
        $hasMore = false;

        // Checking a court takes several lookups, so stop once this page is full.
        foreach ($this->venues($input) as $candidate) {
            $courts = $this->openCourts($candidate, $starts, $ends, $userId, $booked);

            if ($courts === []) {
                continue;
            }

            if ($skip > 0) {
                $skip--;

                continue;
            }

            if (count($found) === self::PER_PAGE) {
                $hasMore = true;

                break;
            }

            $club = $candidate['club'];
            $found[] = [
                'id' => (string) $candidate['venue']->id,
                'name' => (string) $candidate['venue']->name,
                'address' => (string) $club['address'],
                'city' => (string) $club['city'],
                'distance_km' => $candidate['distance'],
                'courts' => $courts,
            ];
        }

        return $this->successResponse(data: ['venues' => $found, 'page' => $page, 'has_more' => $hasMore]);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return Collection<int, array{venue: Tenant, club: array<string, mixed>, distance: float|null}>
     */
    private function venues(array $input): Collection
    {
        $text = mb_strtolower(trim((string) ($input['q'] ?? '')));
        $hasPoint = isset($input['lat'], $input['lng']);
        $radius = (float) ($input['radius_km'] ?? 0);

        return Tenant::query()
            ->with(['venueProfile', 'subscription'])
            ->whereHas('courts', fn ($courts) => $courts->where('is_active', true))
            ->orderBy('name')
            ->get()
            ->map(function (Tenant $venue) use ($text, $hasPoint, $radius, $input): ?array {
                $club = Contract::club($venue);
                $profile = $venue->venueProfile;

                if ($profile === null || $club['status'] !== 'active' || $club['read_only']
                    || ! ($club['settings']['allow_player_open_play'] ?? true)) {
                    return null;
                }

                if ($text !== '' && ! str_contains(mb_strtolower("{$venue->name} {$club['address']} {$club['city']} {$club['province']}"), $text)) {
                    return null;
                }

                $distance = $hasPoint && $profile->latitude !== null && $profile->longitude !== null
                    ? EventFilters::kilometres((float) $input['lat'], (float) $input['lng'], (float) $profile->latitude, (float) $profile->longitude)
                    : null;

                // A venue without a pin can't be said to be nearby.
                if ($hasPoint && $radius > 0 && ($distance === null || $distance > $radius)) {
                    return null;
                }

                return ['venue' => $venue, 'club' => $club, 'distance' => $distance];
            })
            ->filter()
            ->sortBy(fn (array $candidate): float => $candidate['distance'] ?? PHP_FLOAT_MAX)
            ->values();
    }

    /**
     * @param  array{venue: Tenant, club: array<string, mixed>, distance: float|null}  $candidate
     * @param  list<int>  $booked
     * @return list<array<string, mixed>>
     */
    private function openCourts(array $candidate, CarbonImmutable $starts, CarbonImmutable $ends, int $userId, array $booked): array
    {
        $venue = $candidate['venue'];
        $mustAsk = $this->hosting->needsApproval($userId, (int) $venue->id);
        // Some venues agree to every outside session, booked or not.
        $approvesAll = (bool) ($candidate['club']['settings']['require_open_play_approval'] ?? false);
        $timezone = (string) ($venue->venueProfile?->timezone ?: 'Asia/Manila');
        $venue->loadMissing(['courts.operatingHours', 'courts.priceRules']);
        $minutes = (int) $starts->diffInMinutes($ends);

        return $venue->courts
            ->filter(fn (Court $court): bool => Contract::court($court)['status'] === 'active'
                && $this->availability->isAvailable($court, $starts, $ends, null, $timezone, null, $userId))
            ->map(function (Court $court) use ($starts, $ends, $userId, $booked, $timezone, $minutes, $mustAsk, $approvesAll): array {
                $isBooked = in_array((int) $court->id, $booked, true)
                    && $this->courtBookings->refusal($userId, [$court], $starts, $ends, 'it') === null;

                return [
                    'id' => (string) $court->id,
                    'name' => (string) $court->name,
                    'indoor_outdoor' => $court->court_type === 'outdoor' ? 'outdoor' : 'indoor',
                    'price' => PlayerBookingView::lines($court, $starts->setTimezone($timezone), $minutes)[1],
                    'booked' => $isBooked,
                    'needs_approval' => $mustAsk && ($approvesAll || ! $isBooked),
                ];
            })
            ->values()
            ->all();
    }

    /** @return list<int> */
    private function bookedCourtIds(int $userId, CarbonImmutable $starts, CarbonImmutable $ends): array
    {
        return Booking::query()
            ->where('user_id', $userId)
            ->where('status', 'confirmed')
            ->where('starts_at', '<', $ends->utc())
            ->where('ends_at', '>', $starts->utc())
            ->pluck('court_id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }
}
