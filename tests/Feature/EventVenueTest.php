<?php

use App\Models\AppNotification;
use App\Models\Booking;
use App\Models\Court;
use App\Models\EventVenue;
use App\Models\OpenPlayCourtAllocation;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Models\Payment;
use App\Models\PlayerProfile;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\Tournament;
use App\Models\User;
use App\Models\VenueProfile;
use App\Services\BookingAvailabilityService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

use function Pest\Laravel\travelTo;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    travelTo(Carbon::parse('2026-12-01 08:00:00', 'Asia/Manila'));
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->organizer = User::factory()->create(['account_status' => 'active', 'organizer_status' => 'approved', 'email_verified_at' => now()]);
    $this->venue = Tenant::factory()->create(['status' => 'active']);
    VenueProfile::query()->updateOrCreate(['tenant_id' => $this->venue->id], ['status' => 'active', 'timezone' => 'Asia/Manila', 'latitude' => 14.5, 'longitude' => 121.0]);
    $this->court = Court::factory()->create(['tenant_id' => $this->venue->id, 'is_active' => true, 'hourly_rate' => 500]);
    [$this->owner, $this->desk] = collect([['owner', null], ['staff', 'frontdesk']])->map(function (array $role): User {
        $user = User::factory()->create(['account_status' => 'active']);
        TenantUser::query()->create(['tenant_id' => $this->venue->id, 'user_id' => $user->id, 'status' => 'active', 'staff_role' => $role[1], 'role_id' => Role::query()->where('name', $role[0])->firstOrFail()->id]);

        return $user;
    })->all();
});

function outsidePlace(array $venue = [], array $courts = ['Gym A', 'Gym B']): array
{
    return [
        'venue_mode' => 'external',
        'external_venue' => ['name' => 'Barangay Gym', 'address' => '12 Mabini Street', 'barangay' => 'San Roque', 'city' => 'Marikina', 'province' => 'Metro Manila', 'latitude' => 14.63, 'longitude' => 121.09, 'instructions' => 'Use the side gate.', ...$venue],
        'external_courts' => array_map(fn (string $name): array => ['name' => $name], $courts),
    ];
}

function sessionAt(array $place): array
{
    return [
        'organizer_type' => 'personal', 'organizer_id' => 0, 'title' => 'Friday dinks', 'capacity' => 8, 'fee' => '100', 'member_fee' => '0',
        'starts_at' => '2026-12-04T10:00:00+08:00', 'ends_at' => '2026-12-04T12:00:00+08:00', ...$place,
    ];
}

function tournamentAt(array $place): array
{
    return [
        'host' => ['type' => 'personal', 'id' => (string) test()->organizer->id], 'name' => 'Gym Cup', 'match_type' => 'singles', 'format' => 'single_elimination',
        'game' => ['target' => 11, 'win_by' => 2, 'best_of' => 1, 'scoring' => 'side_out'], 'capacity' => 4, 'entry_fee' => '0',
        'starts_at' => '2026-12-04T10:00:00+08:00', 'ends_at' => '2026-12-04T14:00:00+08:00', 'registration_closes_at' => '2026-12-03T20:00:00+08:00', ...$place,
    ];
}

function registered(): array
{
    return ['venue_id' => (string) test()->venue->id, 'court_ids' => [(string) test()->court->id]];
}

function player(): User
{
    $user = User::factory()->create(['account_status' => 'active', 'email_verified_at' => now()]);
    PlayerProfile::query()->updateOrCreate(['user_id' => $user->id], ['display_name' => $user->name]);

    return $user;
}

test('a session at an outside place runs from registration to a match, with no booking and no charge', function (): void {
    $this->actingAs($this->organizer, 'sanctum');
    $data = $this->postJson('/api/v1/open-play', sessionAt(outsidePlace()))->assertCreated()->json('data');

    expect($data['status'])->toBe('published')
        ->and($data['venue'])->toMatchArray(['id' => '', 'name' => 'Barangay Gym', 'city' => 'Marikina', 'address' => '12 Mabini Street', 'external' => true, 'instructions' => 'Use the side gate.'])
        ->and($data['venue']['map_url'])->toContain('14.63,121.09')
        ->and(array_column($data['courts'], 'name'))->toBe(['Gym A', 'Gym B'])
        ->and($data['court_request'])->toBeNull()
        ->and($data['court_fee'])->toBe('0.00');

    $players = collect(range(1, 8))->map(fn (): User => player());
    $players->each(fn (User $player) => $this->actingAs($player, 'sanctum')->postJson("/api/v1/open-play/{$data['id']}/register")->assertCreated());
    $this->getJson("/api/v1/open-play/{$data['id']}")->assertOk();
    $this->getJson('/api/v1/open-play?search=marikina')->assertOk()->assertJsonCount(1, 'data');

    $this->actingAs($this->organizer, 'sanctum')->postJson("/api/v1/open-play/{$data['id']}/start")->assertOk()->assertJsonPath('data.queued_players', 0);
    OpenPlayParticipant::query()->get()->each(fn (OpenPlayParticipant $p) => $this->postJson("/api/v1/open-play/{$data['id']}/participants/{$p->id}/check-in")->assertSuccessful());

    $dashboard = $this->getJson("/api/v1/open-play/{$data['id']}/dashboard")->assertOk()->json('data');
    expect(collect($dashboard['courts'])->filter(fn (array $court): bool => $court['current_match'] !== null))->toHaveCount(2)
        ->and(Booking::query()->count() + Payment::query()->count())->toBe(0);
});

test('a tournament at an outside place takes entries, starts and draws on its own courts', function (): void {
    $slug = $this->actingAs($this->organizer, 'sanctum')->postJson('/api/v1/tournaments', tournamentAt(outsidePlace()))->assertCreated()
        ->assertJsonPath('data.venue.name', 'Barangay Gym')->assertJsonPath('data.court_request', null)->json('data.slug');

    collect(range(1, 4))->each(fn () => $this->actingAs(player(), 'sanctum')->postJson("/api/v1/tournaments/{$slug}/register")->assertCreated());
    $matches = $this->actingAs($this->organizer, 'sanctum')->postJson("/api/v1/tournaments/{$slug}/start")->assertOk()->json('data.matches');

    expect(collect($matches)->pluck('match.court')->filter()->sort()->values()->all())->toBe(['Gym A', 'Gym B'])
        ->and(Booking::query()->count())->toBe(0);
});

test('an outside place needs an address and different court names', function (array $place, string $field): void {
    $this->actingAs($this->organizer, 'sanctum');
    $this->postJson('/api/v1/open-play', sessionAt($place))->assertUnprocessable()->assertJsonValidationErrors($field);
    $this->postJson('/api/v1/tournaments', tournamentAt($place))->assertUnprocessable()->assertJsonValidationErrors($field);

    expect(OpenPlaySession::query()->count() + Tournament::query()->count() + EventVenue::query()->count())->toBe(0)
        ->and(Court::query()->whereNull('tenant_id')->count())->toBe(0);
})->with([
    'no address' => [fn (): array => outsidePlace(['address' => '']), 'external_venue.address'],
    'no courts' => [fn (): array => outsidePlace([], []), 'external_courts'],
    'same name twice' => [fn (): array => outsidePlace([], ['Gym A', 'gym a']), 'external_courts.0.name'],
    'script as a map link' => [fn (): array => outsidePlace(['map_url' => 'javascript:alert(1)']), 'external_venue.map_url'],
    'half a location' => [fn (): array => outsidePlace(['longitude' => null]), 'external_venue.longitude'],
]);

test('editing keeps an outside session\'s courts and only touches its own', function (): void {
    $this->actingAs($this->organizer, 'sanctum');
    $id = $this->postJson('/api/v1/open-play', sessionAt(outsidePlace()))->json('data.id');
    $other = OpenPlaySession::query()->findOrFail($this->postJson('/api/v1/open-play', sessionAt(outsidePlace([], ['Not mine'])))->json('data.id'));
    [$gymA, $gymB] = OpenPlaySession::query()->findOrFail($id)->courts()->orderBy('courts.id')->get()->all();

    $this->patchJson("/api/v1/open-play/{$id}", ['title' => 'New name'])->assertOk()->assertJsonPath('data.venue.name', 'Barangay Gym')->assertJsonCount(2, 'data.courts');
    $courts = $this->patchJson("/api/v1/open-play/{$id}", [...outsidePlace(), 'external_courts' => [
        ['id' => $gymA->id, 'name' => 'Center court'],
        ['id' => $other->court_id, 'name' => 'Taken over'],
        ['id' => $this->court->id, 'name' => 'Venue court'],
    ]])->assertOk()->json('data.courts');

    expect($courts[0])->toBe(['id' => (string) $gymA->id, 'name' => 'Center court'])
        ->and(array_column($courts, 'id'))->not->toContain((string) $other->court_id, (string) $this->court->id)
        ->and($other->court->fresh()->name)->toBe('Not mine')
        ->and($this->court->fresh()->name)->toBe($this->court->name)
        ->and($gymB->fresh()->is_active)->toBeFalse();
});

test('a court with a match on it cannot be taken off the session', function (): void {
    $this->actingAs($this->organizer, 'sanctum');
    $session = OpenPlaySession::query()->findOrFail($this->postJson('/api/v1/open-play', sessionAt(outsidePlace()))->json('data.id'));
    $session->update(['status' => 'in_progress']);
    $match = $session->matches()->create(['team_a' => [1, 2], 'team_b' => [3, 4], 'status' => 'in_progress', 'court_id' => $session->court_id]);
    OpenPlayCourtAllocation::query()->create(['open_play_session_id' => $session->id, 'court_id' => $session->court_id, 'status' => 'in_play', 'current_match_id' => $match->id]);

    $this->patchJson("/api/v1/open-play/{$session->id}", outsidePlace([], ['Another']))->assertUnprocessable()->assertJsonValidationErrors('external_courts');
    $this->patchJson("/api/v1/open-play/{$session->id}", registered())->assertUnprocessable()->assertJsonValidationErrors('venue_mode');
});

test('an event court cannot be booked or found as a venue court, and goes with the event', function (): void {
    $id = $this->actingAs($this->organizer, 'sanctum')->postJson('/api/v1/open-play', sessionAt(outsidePlace()))->json('data.id');
    $court = OpenPlaySession::query()->findOrFail($id)->court;

    expect(app(BookingAvailabilityService::class)->isAvailable($court, '2026-12-06 10:00', '2026-12-06 11:00', null, 'Asia/Manila'))->toBeFalse();
    $this->actingAs(player(), 'sanctum')->postJson('/api/v1/bookings', ['court_id' => $court->id, 'starts_at' => '2026-12-06T10:00:00+08:00', 'duration_minutes' => 60, 'payment_method' => 'pay_at_court', 'expected_total' => '0.00'])->assertUnprocessable();
    $this->getJson("/api/v1/courts/{$court->id}/availability?date=2026-12-06")->assertNotFound();
    expect(collect($this->getJson('/api/v1/public/courts')->json('data'))->pluck('id')->map(fn ($id): int => (int) $id)->all())->not->toContain((int) $court->id);

    $this->actingAs($this->organizer, 'sanctum')->deleteJson("/api/v1/open-play/{$id}")->assertSuccessful();
    expect(Court::query()->whereNull('tenant_id')->count() + EventVenue::query()->count())->toBe(0);
});

test('the venue approves a session that asked for its courts', function (): void {
    $id = $this->actingAs($this->organizer, 'sanctum')->postJson('/api/v1/open-play', sessionAt(registered()))->assertCreated()->json('data.id');
    $player = player();
    $isFree = fn (): bool => app(BookingAvailabilityService::class)->isAvailable($this->court, '2026-12-04 10:00', '2026-12-04 12:00', null, 'Asia/Manila');

    // Players can look, but not join, and the courts stay open to bookings.
    $this->actingAs($player, 'sanctum')->getJson("/api/v1/open-play/{$id}")->assertOk()->assertJsonPath('data.court_request.status', 'pending');
    $this->getJson('/api/v1/open-play')->assertJsonCount(1, 'data');
    $this->postJson("/api/v1/open-play/{$id}/register")->assertConflict()->assertJsonPath('message', fn (string $m): bool => str_contains($m, 'Waiting for the venue'));
    expect($isFree())->toBeTrue()
        ->and(AppNotification::query()->where('type', 'court_request')->pluck('user_id')->all())->toBe([$this->owner->id]);

    $this->actingAs($this->desk, 'sanctum')->postJson("/api/v1/open-play/{$id}/approve")->assertForbidden();
    $this->actingAs($this->organizer, 'sanctum')->postJson("/api/v1/open-play/{$id}/approve")->assertForbidden();
    $this->actingAs($this->owner, 'sanctum')->postJson("/api/v1/open-play/{$id}/approve")->assertOk()->assertJsonPath('data.status', 'published');

    expect($isFree())->toBeFalse()
        ->and(AppNotification::query()->where('user_id', $this->organizer->id)->where('type', 'court_request_decided')->count())->toBe(1)
        ->and(Booking::query()->count())->toBe(0);
    $this->actingAs($player, 'sanctum')->postJson("/api/v1/open-play/{$id}/register")->assertCreated();
});

test('two events can ask for one court but only the first approved gets it', function (): void {
    $this->actingAs($this->organizer, 'sanctum');
    $session = $this->postJson('/api/v1/open-play', sessionAt(registered()))->assertCreated()->json('data.id');
    $slug = $this->postJson('/api/v1/tournaments', tournamentAt(registered()))->assertCreated()->assertJsonPath('data.court_request.status', 'pending')->json('data.slug');

    $this->postJson("/api/v1/tournaments/{$slug}/start")->assertConflict();
    $this->actingAs(player(), 'sanctum')->postJson("/api/v1/tournaments/{$slug}/register")->assertConflict();
    $this->postJson("/api/v1/tournaments/{$slug}/court-request/approve")->assertForbidden();

    $this->actingAs($this->owner, 'sanctum');
    $this->getJson("/api/v1/tournaments/{$slug}")->assertJsonPath('data.can_decide_courts', true);
    $this->postJson("/api/v1/tournaments/{$slug}/court-request/approve")->assertOk()->assertJsonPath('data.court_request.status', 'approved');
    $this->postJson("/api/v1/open-play/{$session}/approve")->assertConflict();
    $this->postJson("/api/v1/tournaments/{$slug}/court-request/approve")->assertConflict();

    $this->actingAs(player(), 'sanctum')->postJson("/api/v1/tournaments/{$slug}/register")->assertCreated();
});

test('after the venue declines, the organizer can move the tournament to an outside place', function (): void {
    $slug = $this->actingAs($this->organizer, 'sanctum')->postJson('/api/v1/tournaments', tournamentAt(registered()))->json('data.slug');

    $this->actingAs($this->owner, 'sanctum')->postJson("/api/v1/tournaments/{$slug}/court-request/decline", [])->assertUnprocessable()->assertJsonValidationErrors('reason');
    $this->postJson("/api/v1/tournaments/{$slug}/court-request/decline", ['reason' => 'Closed for repairs.'])->assertOk();

    $this->actingAs($this->organizer, 'sanctum')->getJson("/api/v1/tournaments/{$slug}")->assertJsonPath('data.court_request', ['status' => 'declined', 'reason' => 'Closed for repairs.']);
    $this->patchJson("/api/v1/tournaments/{$slug}", outsidePlace())->assertOk()->assertJsonPath('data.court_request', null)->assertJsonPath('data.venue.name', 'Barangay Gym');
    $this->actingAs(player(), 'sanctum')->postJson("/api/v1/tournaments/{$slug}/register")->assertCreated();
});

test('a draft asks the venue only when it is published, and not at all once the courts are booked', function (bool $isBooked, string $status): void {
    $this->actingAs($this->organizer, 'sanctum');
    $id = $this->postJson('/api/v1/open-play', sessionAt([...registered(), 'status' => 'draft']))->assertCreated()->json('data.id');
    expect(AppNotification::query()->where('type', 'court_request')->count())->toBe(0);

    if ($isBooked) {
        Booking::factory()->create([
            'tenant_id' => $this->venue->id, 'court_id' => $this->court->id, 'user_id' => $this->organizer->id, 'status' => 'confirmed', 'total_amount' => 0,
            'starts_at' => Carbon::parse('2026-12-04T10:00+08:00')->utc(), 'ends_at' => Carbon::parse('2026-12-04T12:00+08:00')->utc(),
        ]);
    }

    $this->postJson("/api/v1/open-play/{$id}/lifecycle", ['action' => 'publish'])->assertOk();
    expect(OpenPlaySession::query()->findOrFail($id)->getRawOriginal('status'))->toBe($status);
})->with(['not booked' => [false, 'pending_approval'], 'booked since' => [true, 'published']]);
