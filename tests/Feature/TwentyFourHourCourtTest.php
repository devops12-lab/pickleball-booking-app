<?php

use App\Models\Court;
use App\Models\CourtOperatingHour;
use App\Models\Facility;
use App\Models\Tenant;
use App\Models\User;
use App\Models\VenueProfile;
use App\Support\Compat\Contract;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->tenant = Tenant::create([
        'name' => 'Night Owl Pickleball',
        'slug' => 'night-owl-pickleball',
        'business_email' => 'hello@nightowl.test',
        'status' => 'active',
    ]);

    VenueProfile::create([
        'tenant_id' => $this->tenant->id,
        'address' => 'Basak',
        'city' => 'City of Lapu-Lapu',
        'province' => 'Cebu',
        'latitude' => 10.31,
        'longitude' => 123.98,
        'timezone' => 'Asia/Manila',
        'status' => 'active',
    ]);

    $facility = Facility::create([
        'tenant_id' => $this->tenant->id,
        'name' => 'Night Owl Arena',
        'slug' => 'night-owl-arena',
        'address' => 'Basak',
        'city' => 'City of Lapu-Lapu',
        'is_active' => true,
    ]);

    $this->court = Court::create([
        'facility_id' => $facility->id,
        'tenant_id' => $this->tenant->id,
        'name' => 'Floodlit Court',
        'court_code' => 'C1',
        'court_type' => 'outdoor',
        'surface_type' => 'Acrylic',
        'hourly_rate' => 400.00,
        'is_active' => true,
        'status' => 'active',
    ]);

    // Open around the clock, every day, written as 00:00 to midnight.
    foreach (range(0, 6) as $weekday) {
        CourtOperatingHour::create([
            'court_id' => $this->court->id,
            'day_of_week' => $weekday,
            'open_time' => '00:00:00',
            'close_time' => '24:00:00',
            'is_closed' => false,
        ]);
    }
});

test('a court open around the clock offers all 24 hourly rows', function (): void {
    $date = Carbon::now('Asia/Manila')->addDay()->toDateString();

    $response = $this->getJson("/api/v1/venues/{$this->tenant->slug}/booking-day?date={$date}")
        ->assertOk()
        ->assertJsonPath('success', true);

    $rows = $response->json('data.rows');

    expect($rows)->toHaveCount(24)
        ->and($rows[0])->toBe('00:00')
        ->and($rows[23])->toBe('23:00');

    $cells = $response->json('data.courts.0.cells');

    expect($cells)->toHaveCount(24)
        ->and($cells[0])->not->toBeNull()
        ->and($cells[0]['state'])->toBe('available')
        ->and($cells[23])->not->toBeNull()
        ->and($cells[23]['state'])->toBe('available');
});

test('a court open 6 AM to 3 AM offers its late rows past midnight', function (): void {
    CourtOperatingHour::where('court_id', $this->court->id)
        ->update(['open_time' => '06:00:00', 'close_time' => '03:00:00']);

    $date = Carbon::now('Asia/Manila')->addDay()->toDateString();

    $response = $this->getJson("/api/v1/venues/{$this->tenant->slug}/booking-day?date={$date}")
        ->assertOk()
        ->assertJsonPath('success', true);

    $rows = $response->json('data.rows');

    expect($rows)->toHaveCount(21)
        ->and($rows[0])->toBe('06:00')
        ->and($rows[17])->toBe('23:00')
        ->and($rows[18])->toBe('00:00')
        ->and($rows[20])->toBe('02:00');

    $states = array_column($response->json('data.courts.0.cells'), 'state');

    expect($states)->toHaveCount(21)
        ->and(array_unique($states))->toBe(['available']);
});

test('open play sees the late hours and still opens courts', function (): void {
    CourtOperatingHour::where('court_id', $this->court->id)
        ->update(['open_time' => '06:00:00', 'close_time' => '03:00:00']);

    $user = User::create([
        'name' => 'Session Host',
        'email' => 'host@nightowl.test',
        'password' => Hash::make('Password123!'),
        'account_status' => 'active',
    ]);
    $token = $user->createToken('test')->plainTextToken;

    $date = Carbon::now('Asia/Manila')->addDay()->toDateString();
    $afterMidnight = Carbon::parse($date)->addDay()->toDateString();
    $options = fn (string $start, string $end) => $this->withToken($token)->getJson(
        "/api/v1/venues/{$this->tenant->slug}/court-options?starts_at=".rawurlencode($start).'&ends_at='.rawurlencode($end)
    );

    // An evening session sits inside 06:00-03:00 and must not read as closed.
    $options("{$date}T10:00:00+08:00", "{$date}T12:00:00+08:00")
        ->assertOk()
        ->assertJsonPath('data.0.available', true)
        ->assertJsonPath('data.0.reason', null);

    // 1 AM belongs to the day that opened at 6 AM.
    $options("{$afterMidnight}T01:00:00+08:00", "{$afterMidnight}T02:00:00+08:00")
        ->assertOk()
        ->assertJsonPath('data.0.available', true);

    // The pickers read the same window, with the close on the next morning.
    $this->withToken($token)->getJson("/api/v1/venues/{$this->tenant->slug}/hours?date={$date}")
        ->assertOk()
        ->assertJsonPath('data.opens_at', "{$date}T06:00:00+08:00")
        ->assertJsonPath('data.closes_at', $afterMidnight.'T03:00:00+08:00');

    // 4 AM is after the 3 AM close, so the court is refused.
    $options("{$date}T04:00:00+08:00", "{$date}T05:00:00+08:00")
        ->assertOk()
        ->assertJsonPath('data.0.available', false)
        ->assertJsonPath('data.0.reason', 'Outside opening hours (06:00–03:00).');
});

test('the latest close across courts is the one after midnight', function (): void {
    [$open, $close] = Contract::widestWindow('2026-12-05', [
        ['opens_at' => '05:00', 'closes_at' => '23:00'],
        ['opens_at' => '06:00', 'closes_at' => '03:00'],
    ], 'Asia/Manila');

    expect($open->format('H:i'))->toBe('05:00')
        ->and($close->toDateString())->toBe('2026-12-06')
        ->and($close->format('H:i'))->toBe('03:00');
});

test('closing at midnight is read as the end of the day, not the start', function (): void {
    $date = Carbon::now('Asia/Manila')->addDay()->toDateString();

    [$open, $close] = Contract::hoursWindow($date, '00:00', '24:00', 'Asia/Manila');

    expect($open->toDateString())->toBe($date)
        ->and($open->format('H:i'))->toBe('00:00')
        ->and($close->toDateString())->toBe(Carbon::parse($date, 'Asia/Manila')->addDay()->toDateString())
        ->and($close->format('H:i'))->toBe('00:00');
});
