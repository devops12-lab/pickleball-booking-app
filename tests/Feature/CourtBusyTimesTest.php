<?php

use App\Models\Booking;
use App\Models\Court;
use App\Models\CourtBlockedSchedule;
use App\Models\CourtOperatingHour;
use App\Models\EventCourtBooking;
use App\Models\Facility;
use App\Models\OpenPlaySession;
use App\Models\Tenant;
use App\Models\Tournament;
use App\Models\VenueProfile;
use App\Services\BookingAvailabilityService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->venue = Tenant::factory()->create(['slug' => 'busy-venue']);
    VenueProfile::query()->create([
        'tenant_id' => $this->venue->id, 'address' => 'Basak', 'city' => 'Lapu-Lapu', 'province' => 'Cebu',
        'latitude' => 10.31, 'longitude' => 123.98, 'timezone' => 'Asia/Manila', 'status' => 'active',
    ]);
    $facility = Facility::factory()->create(['tenant_id' => $this->venue->id]);
    $this->courts = Court::factory()->count(3)->create([
        'tenant_id' => $this->venue->id, 'facility_id' => $facility->id, 'status' => 'active', 'hourly_rate' => 400,
    ]);
    $this->day = CarbonImmutable::now('Asia/Manila')->addDays(3)->startOfDay();
    $this->at = fn (float $hour): CarbonImmutable => $this->day->addMinutes((int) ($hour * 60))->utc();
    $this->window = fn (float $from, float $to): array => ['starts_at' => ($this->at)($from), 'ends_at' => ($this->at)($to)];
});

/** The three courts open late, always, and closed on the day itself. */
function mixedOpeningHours(): void
{
    foreach (range(0, 6) as $weekday) {
        CourtOperatingHour::query()->create([
            'court_id' => test()->courts[0]->id, 'day_of_week' => $weekday, 'open_time' => '06:00:00', 'close_time' => '02:30:00', 'is_closed' => false,
        ]);
        CourtOperatingHour::query()->create([
            'court_id' => test()->courts[2]->id, 'day_of_week' => $weekday, 'open_time' => '08:00:00', 'close_time' => '20:00:00',
            'is_closed' => $weekday === test()->day->dayOfWeek,
        ]);
    }
}

/** Every kind of booking, closure and event, with the ones that don't keep a court beside them. */
function fillTheDay(): void
{
    [$one, $two, $three] = test()->courts->all();
    $venue = ['tenant_id' => test()->venue->id];
    $window = test()->window;

    foreach (['pending' => 7, 'confirmed' => 8.5, 'cancelled' => 10, 'completed' => 11] as $status => $hour) {
        Booking::factory()->create([...$venue, ...$window($hour, $hour + 1), 'court_id' => $one->id, 'status' => $status]);
    }
    CourtBlockedSchedule::query()->create([...$venue, ...$window(12, 13.5), 'court_id' => $one->id, 'reason' => 'Repair']);
    CourtBlockedSchedule::query()->create([...$venue, ...$window(-1, 1), 'court_id' => $two->id, 'reason' => 'Overnight']);

    $session = fn (float $from, string $status, Court $main): OpenPlaySession => OpenPlaySession::factory()
        ->create([...$venue, ...$window($from, $from + 1), 'court_id' => $main->id, 'status' => $status]);
    $session(14, 'published', $one)->courts()->attach($two->id);
    $session(15, 'pending_approval', $one);
    $session(16, 'cancelled', $two);

    // Played on a booking: it keeps the court only while that booking lasts.
    $link = fn (string $type, int $eventId, Court $court, ?CarbonImmutable $endedAt) => EventCourtBooking::query()->create([
        'event_type' => $type, 'event_id' => $eventId, 'court_id' => $court->id, 'ended_at' => $endedAt,
        'booking_id' => Booking::factory()->create([...$venue, ...$window(23, 23.5), 'court_id' => $court->id, 'status' => 'cancelled'])->id,
    ]);
    $link(EventCourtBooking::OPEN_PLAY, $session(17, 'published', $two)->id, $two, null);
    $link(EventCourtBooking::OPEN_PLAY, $session(18, 'published', $two)->id, $two, CarbonImmutable::now());

    $tournament = fn (float $from, array $state): Tournament => Tournament::factory()->create([
        ...$venue, ...$window($from, $from + 1), 'court_ids' => [(string) $one->id, $two->id], 'host_type' => 'venue', ...$state,
    ]);
    $tournament(19, []);
    $tournament(20, ['host_type' => 'organizer', 'court_request_status' => 'pending']);
    $tournament(21, ['host_type' => 'organizer', 'court_request_status' => 'approved']);
    $link(EventCourtBooking::TOURNAMENT, $tournament(22, ['host_type' => 'organizer', 'court_request_status' => 'pending'])->id, $two, null);
    $tournament(3, ['status' => 'cancelled']);
    $tournament(4, ['tenant_id' => Tenant::factory(), 'court_ids' => [$three->id]]);
}

test('a day read once gives the same answer as asking for each time', function (): void {
    mixedOpeningHours();
    fillTheDay();
    $service = app(BookingAvailabilityService::class);
    $courts = Court::query()->with('operatingHours')->whereKey($this->courts->modelKeys())->get();
    $busy = $service->busyTimes($courts, $this->day, $this->day->addDay()->addHours(6));
    $free = 0;
    $taken = 0;

    foreach ($courts as $court) {
        $fresh = Court::query()->findOrFail($court->id);

        for ($start = $this->day; $start->lessThan($this->day->addDay()->addHours(4)); $start = $start->addMinutes(30)) {
            foreach ([60, 90] as $minutes) {
                $end = $start->addMinutes($minutes);
                $expected = $service->isAvailable($fresh, $start, $end, null, 'Asia/Manila');

                expect($service->isAvailable($court, $start, $end, null, 'Asia/Manila', busy: $busy))
                    ->toBe($expected, "{$court->name} at {$start->format('D H:i')} for {$minutes} minutes")
                    ->and($busy->isBlocked($court->id, $start, $end))->toBe($service->isBlocked($fresh, $start->utc(), $end->utc()));

                $expected ? $free++ : $taken++;
            }
        }
    }

    expect($free)->toBeGreaterThan(50)->and($taken)->toBeGreaterThan(50);
});

test('the booking day shows what is taken and closed without a query for each time', function (): void {
    fillTheDay();
    $queries = 0;
    DB::listen(function () use (&$queries): void {
        $queries++;
    });

    $cells = collect($this->getJson('/api/v1/venues/busy-venue/booking-day?date='.$this->day->toDateString())->assertOk()->json('data.courts'))
        ->mapWithKeys(fn (array $court): array => [$court['id'] => collect($court['cells'])->mapWithKeys(
            fn (array $cell): array => [CarbonImmutable::parse($cell['starts_at'])->setTimezone('Asia/Manila')->format('H') => $cell['state']],
        )]);
    $one = $cells[(string) $this->courts[0]->id];

    expect($queries)->toBeLessThan(30)
        ->and($one->only(['07', '10', '12', '14', '15', '19', '20', '21'])->all())->toBe([
            '07' => 'booked', '10' => 'available', '12' => 'closed', '14' => 'booked', '15' => 'available', '19' => 'booked', '20' => 'available', '21' => 'booked',
        ])
        ->and($cells[(string) $this->courts[2]->id]->unique()->values()->all())->toBe(['available']);
});
