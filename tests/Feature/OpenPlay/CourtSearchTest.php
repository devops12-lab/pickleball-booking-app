<?php

use App\Models\Booking;
use App\Models\Court;
use App\Models\CourtBlockedSchedule;
use App\Models\Tenant;
use App\Models\User;
use App\Models\VenueProfile;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

use function Pest\Laravel\travelTo;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    travelTo(Carbon::parse('2026-12-01 08:00:00', 'Asia/Manila'));
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->player = User::factory()->create(['account_status' => 'active', 'email_verified_at' => now()]);
});

function searchableCourt(string $venueName, float $latitude = 14.5, array $settings = [], array $court = []): Court
{
    $venue = Tenant::factory()->create(['status' => 'active', 'name' => $venueName]);
    VenueProfile::query()->updateOrCreate(['tenant_id' => $venue->id], [
        'status' => 'active', 'timezone' => 'Asia/Manila', 'latitude' => $latitude, 'longitude' => 121.0, 'settings' => $settings,
    ]);

    return Court::factory()->create(['tenant_id' => $venue->id, 'is_active' => true, 'hourly_rate' => 500, ...$court]);
}

function takeCourt(Court $court, ?User $user = null): void
{
    Booking::factory()->create([
        'tenant_id' => $court->tenant_id, 'court_id' => $court->id, 'user_id' => $user?->id, 'status' => 'confirmed',
        'starts_at' => Carbon::parse('2026-12-04T10:00:00+08:00')->utc(), 'ends_at' => Carbon::parse('2026-12-04T12:00:00+08:00')->utc(),
    ]);
}

function searchCourts(array $query = [])
{
    return test()->actingAs(test()->player, 'sanctum')->getJson('/api/v1/open-play/court-search?'.http_build_query([
        'starts_at' => '2026-12-04T10:00:00+08:00', 'ends_at' => '2026-12-04T12:00:00+08:00', ...$query,
    ]));
}

test('only courts free for the whole time are listed', function (): void {
    searchableCourt('Open Club');
    takeCourt(searchableCourt('Taken Club'), User::factory()->create());
    searchableCourt('Resting Club', court: ['is_active' => false]);
    searchableCourt('Members Club', settings: ['allow_player_open_play' => false]);
    $closed = searchableCourt('Repair Club');
    CourtBlockedSchedule::query()->create([
        'tenant_id' => $closed->tenant_id, 'court_id' => $closed->id, 'reason' => 'Resurfacing',
        'starts_at' => Carbon::parse('2026-12-04T11:00:00+08:00')->utc(), 'ends_at' => Carbon::parse('2026-12-04T15:00:00+08:00')->utc(),
    ]);

    searchCourts()->assertOk()
        ->assertJsonCount(1, 'data.venues')
        ->assertJsonPath('data.venues.0.name', 'Open Club')
        ->assertJsonPath('data.venues.0.courts.0.booked', false)
        ->assertJsonPath('data.venues.0.courts.0.needs_approval', true);
});

test('nearby puts the closest venue first and leaves out distant ones', function (): void {
    searchableCourt('Far Club', 16.4);
    searchableCourt('Mid Club', 14.6);
    searchableCourt('Near Club', 14.51);

    $names = searchCourts(['lat' => 14.5, 'lng' => 121.0, 'radius_km' => 50])->assertOk()->json('data.venues.*.name');
    expect($names)->toBe(['Near Club', 'Mid Club']);

    expect(searchCourts(['q' => 'far'])->json('data.venues.*.name'))->toBe(['Far Club']);
});

test('a court the player booked is marked as theirs', function (): void {
    takeCourt(searchableCourt('Open Club'), $this->player);
    takeCourt(searchableCourt('Strict Club', settings: ['require_open_play_approval' => true]), $this->player);

    searchCourts()->assertOk()
        ->assertJsonPath('data.venues.0.courts.0.booked', true)
        ->assertJsonPath('data.venues.0.courts.0.needs_approval', false)
        ->assertJsonPath('data.venues.1.courts.0.needs_approval', true);
});

test('results come in pages', function (): void {
    foreach (range(11, 22) as $n) {
        searchableCourt("Club {$n}");
    }

    searchCourts()->assertJsonCount(10, 'data.venues')->assertJsonPath('data.has_more', true);
    searchCourts(['page' => 2])->assertJsonCount(2, 'data.venues')->assertJsonPath('data.venues.0.name', 'Club 21')->assertJsonPath('data.has_more', false);
});

test('the search needs a sign-in and a usable time', function (): void {
    $this->getJson('/api/v1/open-play/court-search')->assertUnauthorized();
    searchCourts(['ends_at' => '2026-12-04T10:30:00+08:00'])->assertUnprocessable()->assertJsonValidationErrors('ends_at');
    searchCourts(['starts_at' => '2026-11-04T10:00:00+08:00'])->assertUnprocessable()->assertJsonValidationErrors('starts_at');
});
