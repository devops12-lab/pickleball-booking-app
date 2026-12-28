<?php

use App\Models\AppNotification;
use App\Models\Booking;
use App\Models\Court;
use App\Models\EventCourtBooking;
use App\Models\OpenPlaySession;
use App\Models\Payment;
use App\Models\PlayerProfile;
use App\Models\Tenant;
use App\Models\TenantPaymentMethod;
use App\Models\Tournament;
use App\Models\User;
use App\Models\VenueProfile;
use App\Services\BookingAvailabilityService;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

use function Pest\Laravel\travelTo;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    travelTo(Carbon::parse('2026-12-01 08:00:00', 'Asia/Manila'));
    $this->seed(RolesAndPermissionsSeeder::class);

    $venue = Tenant::factory()->create(['status' => 'active']);
    VenueProfile::query()->updateOrCreate(['tenant_id' => $venue->id], ['status' => 'active', 'timezone' => 'Asia/Manila', 'latitude' => 14.5, 'longitude' => 121.0]);
    $this->court = Court::factory()->create(['tenant_id' => $venue->id, 'is_active' => true, 'hourly_rate' => 500]);
    $this->secondCourt = Court::factory()->create(['tenant_id' => $venue->id, 'is_active' => true, 'hourly_rate' => 500]);
    $this->organizer = User::factory()->create(['account_status' => 'active', 'organizer_status' => 'approved', 'email_verified_at' => now()]);
});

/** An open-play session from 10 to noon in Manila. */
function hostSession(array $attributes = []): array
{
    return [
        'organizer_type' => 'personal',
        'organizer_id' => 0,
        'venue_id' => test()->court->tenant_id,
        'title' => 'Friday dinks',
        'court_ids' => [test()->court->id],
        'starts_at' => '2026-12-04T10:00:00+08:00',
        'ends_at' => '2026-12-04T12:00:00+08:00',
        'capacity' => 8,
        'fee' => '0',
        'member_fee' => '0',
        ...$attributes,
    ];
}

/** The only payment method the venue has set up. */
function venueTakes(string $type): void
{
    TenantPaymentMethod::query()->create([
        'tenant_id' => test()->court->tenant_id,
        'name' => ucfirst($type),
        'type' => $type,
        'account_name' => 'Venue',
        'account_number' => '09170000000',
        'is_active' => true,
        'sort_order' => 1,
    ]);
}

function hostTournament(array $attributes = []): array
{
    return [
        'host' => ['type' => 'personal', 'id' => (string) test()->organizer->id],
        'name' => 'Dink Cup',
        'match_type' => 'singles',
        'format' => 'single_elimination',
        'game' => ['target' => 11, 'win_by' => 2, 'best_of' => 1, 'scoring' => 'side_out'],
        'venue_id' => (string) test()->court->tenant_id,
        'court_ids' => [(string) test()->court->id],
        'starts_at' => '2026-12-04T10:00:00+08:00',
        'ends_at' => '2026-12-04T12:00:00+08:00',
        'registration_closes_at' => '2026-12-03T20:00:00+08:00',
        'capacity' => 8,
        'entry_fee' => '0',
        ...$attributes,
    ];
}

test('without a booking the event waits for the venue, and nothing is booked or reserved', function (string $url, Closure $payload): void {
    $this->actingAs($this->organizer, 'sanctum')->postJson($url, $payload())->assertCreated();

    $event = OpenPlaySession::query()->first() ?? Tournament::query()->firstOrFail();
    expect($event->court_request_status)->toBe('pending')
        ->and(Booking::query()->count() + EventCourtBooking::query()->count() + Payment::query()->count())->toBe(0)
        ->and(app(BookingAvailabilityService::class)->isAvailable($this->court, '2026-12-04 10:00', '2026-12-04 12:00', null, 'Asia/Manila'))->toBeTrue();
})->with([
    'session' => ['/api/v1/open-play', fn (): array => hostSession()],
    'tournament' => ['/api/v1/tournaments', fn (): array => hostTournament()],
    'older tournament route' => ['/api/v1/organizers/tournaments', fn (): array => [
        'name' => 'Dink Cup', 'format' => 'single_elimination', 'tenant_id' => test()->court->tenant_id,
        'starts_at' => '2026-12-04T10:00:00+08:00', 'ends_at' => '2026-12-04T12:00:00+08:00',
    ]],
]);

test('a booking that cannot be used leaves the decision to the venue', function (Closure $booking): void {
    $booking();

    $this->actingAs($this->organizer, 'sanctum')
        ->postJson('/api/v1/open-play', hostSession())
        ->assertCreated()
        ->assertJsonPath('data.status', 'pending_approval');

    expect(EventCourtBooking::query()->count())->toBe(0);
})->with([
    'cancelled' => [fn () => bookCourt(test()->organizer, test()->court, '2026-12-04T10:00+08:00', '2026-12-04T12:00+08:00', ['status' => 'cancelled'])],
    'too short' => [fn () => bookCourt(test()->organizer, test()->court, '2026-12-04T10:00+08:00', '2026-12-04T11:00+08:00')],
    'other court' => [fn () => bookCourt(test()->organizer, test()->secondCourt, '2026-12-04T10:00+08:00', '2026-12-04T12:00+08:00')],
    'unpaid at a venue that takes payment first' => [function (): void {
        venueTakes('gcash');
        bookCourt(test()->organizer, test()->court, '2026-12-04T10:00+08:00', '2026-12-04T12:00+08:00', ['total_amount' => 1000, 'payment_method' => 'gcash']);
    }],
]);

test('a court someone else booked cannot be asked for', function (): void {
    bookCourt(User::factory()->create(), $this->court, '2026-12-04T10:00+08:00', '2026-12-04T12:00+08:00');

    $this->actingAs($this->organizer, 'sanctum')->postJson('/api/v1/open-play', hostSession())->assertUnprocessable()->assertJsonStructure(['errors' => ['court_ids']]);
    $this->postJson('/api/v1/tournaments', hostTournament())->assertUnprocessable()->assertJsonStructure(['errors' => ['court_ids']]);
});

test('back to back bookings on every court cover one event', function (): void {
    bookCourt($this->organizer, $this->court, '2026-12-04T10:00+08:00', '2026-12-04T11:00+08:00');
    bookCourt($this->organizer, $this->court, '2026-12-04T11:00+08:00', '2026-12-04T12:00+08:00');
    bookCourt($this->organizer, $this->secondCourt, '2026-12-04T09:00+08:00', '2026-12-04T13:00+08:00');

    $this->actingAs($this->organizer, 'sanctum')
        ->postJson('/api/v1/open-play', hostSession(['court_ids' => [$this->court->id, $this->secondCourt->id]]))
        ->assertCreated()
        ->assertJsonPath('data.court_fee', '0.00');

    expect(EventCourtBooking::query()->whereNull('ended_at')->count())->toBe(3);
});

test('a booking paid in full works where the venue takes payment first', function (): void {
    venueTakes('gcash');
    $booking = bookCourt($this->organizer, $this->court, '2026-12-04T10:00+08:00', '2026-12-04T12:00+08:00', ['total_amount' => 1000]);
    Payment::query()->create(['tenant_id' => $booking->tenant_id, 'booking_id' => $booking->id, 'user_id' => $this->organizer->id, 'amount' => 1000, 'payment_method' => 'gcash', 'transaction_reference' => 'GC-1', 'status' => 'verified']);

    $this->actingAs($this->organizer, 'sanctum')->postJson('/api/v1/open-play', hostSession())->assertCreated();
});

test('an unpaid booking works where the venue takes cash on site', function (): void {
    venueTakes('gcash');
    venueTakes('cash');
    bookCourt($this->organizer, $this->court, '2026-12-04T10:00+08:00', '2026-12-04T12:00+08:00', ['total_amount' => 1000, 'payment_method' => 'gcash']);

    $this->actingAs($this->organizer, 'sanctum')->postJson('/api/v1/open-play', hostSession())->assertCreated();
});

test('one booking cannot hold two events at the same time', function (): void {
    bookCourt($this->organizer, $this->court, '2026-12-04T10:00+08:00', '2026-12-04T14:00+08:00');
    $this->actingAs($this->organizer, 'sanctum');

    $this->postJson('/api/v1/tournaments', hostTournament())->assertCreated();
    $this->postJson('/api/v1/open-play', hostSession())->assertUnprocessable()->assertJsonStructure(['errors' => ['court_ids']]);
    $this->postJson('/api/v1/tournaments', hostTournament(['name' => 'Second Cup']))->assertUnprocessable()->assertJsonStructure(['errors' => ['court_ids']]);
    $this->postJson('/api/v1/open-play', hostSession(['starts_at' => '2026-12-04T12:00:00+08:00', 'ends_at' => '2026-12-04T14:00:00+08:00']))->assertCreated();
});

test('an event that moves past its booking waits for the venue, and booking the rest ends the wait', function (): void {
    bookCourt($this->organizer, $this->court, '2026-12-04T10:00+08:00', '2026-12-04T12:00+08:00');
    $this->actingAs($this->organizer, 'sanctum');
    $session = $this->postJson('/api/v1/open-play', hostSession())->assertCreated()->json('data.id');

    $this->patchJson("/api/v1/open-play/{$session}", hostSession(['title' => 'New name']))->assertOk();
    $this->patchJson("/api/v1/open-play/{$session}", hostSession(['ends_at' => '2026-12-04T13:00:00+08:00']))
        ->assertOk()
        ->assertJsonPath('data.status', 'pending_approval');
    expect(EventCourtBooking::query()->count())->toBe(0);

    bookCourt($this->organizer, $this->court, '2026-12-04T12:00+08:00', '2026-12-04T13:00+08:00');
    $this->getJson("/api/v1/open-play/{$session}")->assertOk()->assertJsonPath('data.status', 'published')->assertJsonPath('data.court_request', null);
    expect(EventCourtBooking::query()->whereNull('ended_at')->count())->toBe(2);
});

test('a session made before bookings were required keeps working', function (): void {
    $session = OpenPlaySession::factory()->create([
        'tenant_id' => $this->court->tenant_id, 'court_id' => $this->court->id, 'organizer_type' => 'personal',
        'organizer_id' => $this->organizer->id, 'host_id' => $this->organizer->id, 'status' => 'published', 'members_only' => false, 'fee' => 0,
        'starts_at' => Carbon::parse('2026-12-04T10:00+08:00')->utc(), 'ends_at' => Carbon::parse('2026-12-04T12:00+08:00')->utc(), 'registration_deadline' => Carbon::parse('2026-12-04T10:00+08:00')->utc(),
    ]);
    $session->courts()->sync([$this->court->id]);

    $this->actingAs($this->organizer, 'sanctum')->patchJson("/api/v1/open-play/{$session->id}", hostSession(['title' => 'New name']))->assertOk();
    $this->actingAs(User::factory()->create(['account_status' => 'active']), 'sanctum')->postJson("/api/v1/open-play/{$session->id}/register")->assertCreated();
});

test('a cancelled booking stops the event, frees the court and tells the organizer once', function (): void {
    $booking = bookCourt($this->organizer, $this->court, '2026-12-04T10:00+08:00', '2026-12-04T12:00+08:00');
    $this->actingAs($this->organizer, 'sanctum');
    $session = OpenPlaySession::query()->findOrFail($this->postJson('/api/v1/open-play', hostSession())->json('data.id'));
    $isFree = fn (): bool => app(BookingAvailabilityService::class)->isAvailable($this->court, '2026-12-04 10:00', '2026-12-04 12:00', null, 'Asia/Manila');
    expect($isFree())->toBeFalse();

    $booking->update(['status' => 'cancelled']);
    $booking->touch();

    $this->postJson("/api/v1/open-play/{$session->id}/start")->assertConflict();
    $this->actingAs(User::factory()->create(['account_status' => 'active']), 'sanctum')->postJson("/api/v1/open-play/{$session->id}/register")->assertConflict();
    expect($isFree())->toBeTrue()
        ->and(AppNotification::query()->where('user_id', $this->organizer->id)->where('type', 'event_booking_lost')->count())->toBe(1);

    // Booking the same time again brings the session back.
    bookCourt($this->organizer, $this->court, '2026-12-04T10:00+08:00', '2026-12-04T12:00+08:00');
    $this->postJson("/api/v1/open-play/{$session->id}/register")->assertCreated();
    expect($isFree())->toBeFalse();
});

test('a tournament that lost its booking takes no entries and cannot start', function (): void {
    $booking = bookCourt($this->organizer, $this->court, '2026-12-04T10:00+08:00', '2026-12-04T12:00+08:00');
    $this->actingAs($this->organizer, 'sanctum');
    $slug = $this->postJson('/api/v1/tournaments', hostTournament())->assertCreated()->json('data.slug');
    $booking->update(['starts_at' => $booking->starts_at->addDay(), 'ends_at' => $booking->ends_at->addDay()]);

    $this->postJson("/api/v1/tournaments/{$slug}/start")->assertConflict()->assertJsonPath('message', fn (string $message): bool => str_contains($message, 'no longer has a booking'));

    $player = User::factory()->create(['account_status' => 'active']);
    PlayerProfile::query()->create(['user_id' => $player->id, 'display_name' => 'Pat']);
    $this->actingAs($player, 'sanctum')->postJson("/api/v1/tournaments/{$slug}/register")->assertConflict();
});

test('a draw that cannot fit in the booked time is refused', function (): void {
    bookCourt($this->organizer, $this->court, '2026-12-04T10:00+08:00', '2026-12-04T12:00+08:00');

    $this->actingAs($this->organizer, 'sanctum')
        ->postJson('/api/v1/tournaments', hostTournament(['format' => 'round_robin', 'capacity' => 16]))
        ->assertUnprocessable()
        ->assertJsonPath('errors.capacity.0', fn (string $message): bool => str_contains($message, '120 matches'));
});

test('an organizer can book two courts for the same time but a player cannot', function (string $status, int $second): void {
    venueTakes('cash');
    $user = User::factory()->create(['account_status' => 'active', 'organizer_status' => $status, 'email_verified_at' => now()]);

    if ($status !== 'approved') {
        PlayerProfile::query()->create(['user_id' => $user->id, 'display_name' => 'Pat']);
    }

    $book = fn (Court $court) => $this->actingAs($user, 'sanctum')->postJson('/api/v1/bookings', [
        'court_id' => $court->id, 'starts_at' => CarbonImmutable::parse('2026-12-04T10:00+08:00')->toIso8601String(),
        'duration_minutes' => 120, 'payment_method' => 'pay_at_court', 'expected_total' => '1000.00',
    ]);

    $book($this->court)->assertCreated();
    $book($this->secondCourt)->assertStatus($second);
    $this->getJson('/api/v1/bookings/'.Booking::query()->firstOrFail()->id)->assertOk();
})->with(['organizer' => ['approved', 201], 'player' => ['none', 422]]);

test('a host sees their own booked court as free to host on', function (): void {
    bookCourt($this->organizer, $this->court, '2026-12-04T10:00+08:00', '2026-12-04T12:00+08:00');
    $url = "/api/v1/venues/{$this->court->tenant_id}/court-options?".http_build_query(['starts_at' => '2026-12-04T10:00:00+08:00', 'ends_at' => '2026-12-04T12:00:00+08:00']);

    $this->actingAs($this->organizer, 'sanctum')->getJson($url)->assertOk()->assertJsonPath('data.0.available', true);
    $this->actingAs(User::factory()->create(['account_status' => 'active']), 'sanctum')->getJson($url)
        ->assertOk()
        ->assertJsonPath('data.0.available', false)
        ->assertJsonPath('data.0.reason', 'Taken 10:00 AM to 12:00 PM.');
});

test('an organizer sees only their own bookings and what is played on them', function (): void {
    $booking = bookCourt($this->organizer, $this->court, '2026-12-04T10:00+08:00', '2026-12-04T12:00+08:00');
    bookCourt($this->organizer, $this->secondCourt, '2026-12-05T10:00+08:00', '2026-12-05T12:00+08:00', ['status' => 'pending']);
    bookCourt(User::factory()->create(), $this->secondCourt, '2026-12-06T10:00+08:00', '2026-12-06T12:00+08:00');
    $this->actingAs($this->organizer, 'sanctum')->postJson('/api/v1/open-play', hostSession())->assertCreated();

    $this->getJson('/api/v1/organizer/court-bookings')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.id', (string) $booking->id)
        ->assertJsonPath('data.0.usable', true)
        ->assertJsonPath('data.0.events.0.name', 'Friday dinks')
        ->assertJsonPath('data.1.usable', false);
});
