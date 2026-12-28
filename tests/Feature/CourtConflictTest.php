<?php

use App\Models\Booking;
use App\Models\Court;
use App\Models\OpenPlaySession;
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
});

/**
 * @return array{venue: Tenant, court: Court, owner: User}
 */
function venueWithCourt(array $settings = []): array
{
    test()->seed(RolesAndPermissionsSeeder::class);
    $venue = Tenant::factory()->create(['status' => 'active']);
    VenueProfile::query()->updateOrCreate(['tenant_id' => $venue->id], [
        'status' => 'active',
        'timezone' => 'Asia/Manila',
        'settings' => $settings,
    ]);
    $owner = User::factory()->create(['account_status' => 'active']);
    addToVenue($venue, $owner, 'owner');

    return ['venue' => $venue, 'court' => Court::factory()->create(['tenant_id' => $venue->id, 'is_active' => true, 'hourly_rate' => 500]), 'owner' => $owner];
}

function addToVenue(Tenant $venue, User $user, string $role, ?string $staffRole = null, string $status = 'active'): void
{
    TenantUser::query()->create([
        'tenant_id' => $venue->id,
        'user_id' => $user->id,
        'role_id' => Role::query()->where('name', $role)->firstOrFail()->id,
        'staff_role' => $staffRole,
        'status' => $status,
    ]);
}

function clubOrganizer(): User
{
    return User::factory()->create(['account_status' => 'active', 'organizer_status' => 'approved']);
}

/** Ten to noon in Manila, three days from now. */
function sessionOn(Court $court, array $attributes = []): OpenPlaySession
{
    $session = OpenPlaySession::factory()->create([
        'tenant_id' => $court->tenant_id,
        'court_id' => $court->id,
        'starts_at' => Carbon::parse('2026-12-04 10:00', 'Asia/Manila')->utc(),
        'ends_at' => Carbon::parse('2026-12-04 12:00', 'Asia/Manila')->utc(),
        'status' => 'published',
        ...$attributes,
    ]);
    $session->courts()->sync([$court->id]);

    return $session;
}

function sessionPayload(Court $court, array $attributes = []): array
{
    return [
        'organizer_type' => 'personal',
        'organizer_id' => 0,
        'venue_id' => $court->tenant_id,
        'title' => 'Organizer night',
        'court_ids' => [$court->id],
        'starts_at' => '2026-12-04T10:00:00+08:00',
        'ends_at' => '2026-12-04T12:00:00+08:00',
        'capacity' => 8,
        'fee' => '0',
        'member_fee' => '0',
        ...$attributes,
    ];
}

function isCourtFree(Court $court, string $from, string $to): bool
{
    return app(BookingAvailabilityService::class)
        ->isAvailable($court, "2026-12-04 {$from}", "2026-12-04 {$to}", null, 'Asia/Manila');
}

test('a session keeps its courts only while it can still be played there', function (string $status, bool $isFree): void {
    ['court' => $court] = venueWithCourt();
    sessionOn($court, ['status' => $status]);

    expect(isCourtFree($court, '11:00', '13:00'))->toBe($isFree)
        ->and(isCourtFree($court, '12:00', '13:00'))->toBeTrue();
})->with([
    'published' => ['published', false],
    'check-in open' => ['check_in_open', false],
    'in progress' => ['in_progress', false],
    'draft' => ['draft', true],
    'waiting for the venue' => ['pending_approval', true],
    'cancelled' => ['cancelled', true],
    'finished' => ['completed', true],
]);

test('a venue tournament keeps its courts and an outside one relies on its bookings', function (string $hostType, bool $isFree): void {
    ['venue' => $venue, 'court' => $court, 'owner' => $owner] = venueWithCourt();
    Tournament::factory()->create([
        'tenant_id' => $venue->id,
        'venue_id' => $venue->id,
        'organizer_id' => $owner->id,
        'host_type' => $hostType,
        'host_id' => $hostType === 'venue' ? $venue->id : $owner->id,
        'court_ids' => [(string) $court->id],
        'starts_at' => Carbon::parse('2026-12-04 09:00', 'Asia/Manila')->utc(),
        'ends_at' => Carbon::parse('2026-12-04 17:00', 'Asia/Manila')->utc(),
        'status' => 'registration',
        'entry_fee' => 0,
        'max_teams' => 16,
    ]);

    expect(isCourtFree($court, '11:00', '12:00'))->toBe($isFree);
})->with(['venue' => ['venue', false], 'outside organizer' => ['personal', true]]);

test('front desk cannot book a court during a session and sees the session on the calendar', function (): void {
    ['venue' => $venue, 'court' => $court, 'owner' => $owner] = venueWithCourt();
    $session = sessionOn($court);
    Booking::factory()->create([
        'tenant_id' => $venue->id,
        'court_id' => $court->id,
        'status' => 'confirmed',
        'starts_at' => Carbon::parse('2026-12-04 06:00', 'Asia/Manila')->utc(),
        'ends_at' => Carbon::parse('2026-12-04 07:00', 'Asia/Manila')->utc(),
    ]);
    $this->actingAs($owner, 'sanctum');

    $this->postJson("/api/v1/clubs/{$venue->slug}/bookings/walk-in", [
        'court_id' => $court->id,
        'guest_name' => 'Walk In',
        'starts_at' => '2026-12-04T11:00:00+08:00',
        'ends_at' => '2026-12-04T12:00:00+08:00',
    ])->assertConflict();
    $blocks = collect($this->getJson("/api/v1/clubs/{$venue->slug}/calendar?date=2026-12-04")->assertOk()->json('data.blocks'));

    expect(Booking::query()->count())->toBe(1)
        ->and($blocks->pluck('reservation_type')->all())->toBe(['booking', 'open_play'])
        ->and($blocks->firstWhere('reservation_type', 'open_play')['label'])->toBe($session->title);
});

test('an organizer can run a session on the court they booked and pays no second court fee', function (): void {
    ['venue' => $venue, 'court' => $court] = venueWithCourt();
    $organizer = clubOrganizer();
    Booking::factory()->create([
        'tenant_id' => $venue->id,
        'court_id' => $court->id,
        'user_id' => $organizer->id,
        'status' => 'confirmed',
        'starts_at' => Carbon::parse('2026-12-04 10:00', 'Asia/Manila')->utc(),
        'ends_at' => Carbon::parse('2026-12-04 12:00', 'Asia/Manila')->utc(),
    ]);

    $this->actingAs($organizer, 'sanctum')->postJson('/api/v1/open-play', sessionPayload($court))->assertCreated();

    expect(OpenPlaySession::query()->sole())->court_fee->toBe('0.00')->status->value->toBe('published');
});

test('a session is refused on a court someone else booked', function (): void {
    ['venue' => $venue, 'court' => $court] = venueWithCourt();
    Booking::factory()->create([
        'tenant_id' => $venue->id,
        'court_id' => $court->id,
        'status' => 'confirmed',
        'starts_at' => Carbon::parse('2026-12-04 11:00', 'Asia/Manila')->utc(),
        'ends_at' => Carbon::parse('2026-12-04 12:00', 'Asia/Manila')->utc(),
    ]);

    $this->actingAs(clubOrganizer(), 'sanctum')
        ->postJson('/api/v1/open-play', sessionPayload($court))
        ->assertUnprocessable()
        ->assertJsonPath('errors.court_ids.0', "{$court->name} is already taken at that time.");

    expect(OpenPlaySession::query()->count())->toBe(0);
});

test('a session can be edited without clashing with itself but not moved onto another one', function (): void {
    ['court' => $court] = venueWithCourt();
    $organizer = clubOrganizer();
    $session = sessionOn($court, ['organizer_type' => 'personal', 'organizer_id' => $organizer->id, 'host_id' => $organizer->id, 'max_participants' => 8]);
    sessionOn($court, [
        'starts_at' => Carbon::parse('2026-12-04 14:00', 'Asia/Manila')->utc(),
        'ends_at' => Carbon::parse('2026-12-04 16:00', 'Asia/Manila')->utc(),
    ]);
    bookCourt($organizer, $court, '2026-12-04T10:00+08:00', '2026-12-04T13:00+08:00');
    $this->actingAs($organizer, 'sanctum');

    $this->patchJson("/api/v1/open-play/{$session->id}", sessionPayload($court, ['ends_at' => '2026-12-04T13:00:00+08:00']))->assertOk();
    $this->patchJson("/api/v1/open-play/{$session->id}", sessionPayload($court, ['ends_at' => '2026-12-04T15:00:00+08:00']))->assertUnprocessable();

    expect($session->fresh()->ends_at->toIso8601String())->toBe('2026-12-04T05:00:00+00:00');
});

test('a draft cannot be published onto a court that was taken since', function (): void {
    ['court' => $court] = venueWithCourt();
    $organizer = clubOrganizer();
    $draft = sessionOn($court, ['organizer_type' => 'personal', 'organizer_id' => $organizer->id, 'host_id' => $organizer->id, 'status' => 'draft']);
    sessionOn($court);

    $this->actingAs($organizer, 'sanctum')
        ->postJson("/api/v1/open-play/{$draft->id}/lifecycle", ['action' => 'publish'])
        ->assertConflict();

    expect($draft->fresh()->status->value)->toBe('draft');
});

test('an outside organizer cannot publish past a venue that approves sessions', function (string $stored): void {
    ['court' => $court] = venueWithCourt(['require_open_play_approval' => true]);
    $organizer = clubOrganizer();
    $session = sessionOn($court, ['organizer_type' => 'personal', 'organizer_id' => $organizer->id, 'host_id' => $organizer->id, 'status' => $stored]);

    $this->actingAs($organizer, 'sanctum')->postJson("/api/v1/open-play/{$session->id}/lifecycle", ['action' => 'publish']);

    expect($session->fresh()->getRawOriginal('status'))->toBe('pending_approval');
})->with(['draft', 'pending_approval']);

test('only an active owner or manager approves an outside session', function (string $role, ?string $staffRole, string $status, bool $isAllowed): void {
    ['venue' => $venue, 'court' => $court] = venueWithCourt();
    $session = sessionOn($court, ['organizer_type' => 'personal', 'status' => 'pending_approval']);
    $member = User::factory()->create(['account_status' => 'active']);
    addToVenue($venue, $member, $role, $staffRole, $status);

    $response = $this->actingAs($member, 'sanctum')->postJson("/api/v1/open-play/{$session->id}/approve");

    $isAllowed ? $response->assertOk() : $response->assertForbidden();
    expect($session->fresh()->getRawOriginal('status'))->toBe($isAllowed ? 'published' : 'pending_approval');
})->with([
    'owner' => ['owner', null, 'active', true],
    'manager' => ['staff', 'manager', 'active', true],
    'front desk' => ['staff', 'frontdesk', 'active', false],
    'former manager' => ['staff', 'manager', 'inactive', false],
]);

test('approval is refused when the court was booked in the meantime', function (): void {
    ['venue' => $venue, 'court' => $court, 'owner' => $owner] = venueWithCourt();
    $session = sessionOn($court, ['organizer_type' => 'personal', 'status' => 'pending_approval']);
    Booking::factory()->create([
        'tenant_id' => $venue->id,
        'court_id' => $court->id,
        'status' => 'confirmed',
        'starts_at' => $session->starts_at,
        'ends_at' => $session->ends_at,
    ]);

    $this->actingAs($owner, 'sanctum')->postJson("/api/v1/open-play/{$session->id}/approve")->assertConflict();

    expect($session->fresh()->getRawOriginal('status'))->toBe('pending_approval');
});

test('a tournament is refused on a taken court and keeps its length when it moves', function (): void {
    ['venue' => $venue, 'court' => $court, 'owner' => $owner] = venueWithCourt();
    sessionOn($court);
    $payload = [
        'host' => ['type' => 'venue', 'id' => (string) $venue->id],
        'name' => 'Venue Open',
        'match_type' => 'singles',
        'format' => 'single_elimination',
        'game' => ['target' => 11, 'win_by' => 2, 'best_of' => 1, 'scoring' => 'side_out'],
        'venue_id' => (string) $venue->id,
        'court_ids' => [(string) $court->id],
        'starts_at' => '2026-12-04T09:00:00+08:00',
        'ends_at' => '2026-12-04T13:00:00+08:00',
        'registration_closes_at' => '2026-12-03T09:00:00+08:00',
        'capacity' => 8,
        'entry_fee' => 0,
    ];
    $this->actingAs($owner, 'sanctum');

    $this->postJson('/api/v1/tournaments', $payload)
        ->assertUnprocessable()
        ->assertJsonPath('errors.court_ids.0', "{$court->name} is already taken during the tournament. Choose another court or time.");
    $slug = $this->postJson('/api/v1/tournaments', [
        ...$payload,
        'starts_at' => '2026-12-05T09:00:00+08:00',
        'ends_at' => '2026-12-05T13:00:00+08:00',
    ])->assertCreated()->json('data.slug');
    $this->patchJson("/api/v1/tournaments/{$slug}", ['starts_at' => '2026-12-05T10:00:00+08:00'])->assertOk();

    expect(Tournament::query()->sole()->ends_at->toIso8601String())->toBe('2026-12-05T06:00:00+00:00');
});
