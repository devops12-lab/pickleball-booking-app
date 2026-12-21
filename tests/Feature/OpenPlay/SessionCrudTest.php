<?php

use App\Models\AuditLog;
use App\Models\Club;
use App\Models\ClubMember;
use App\Models\Court;
use App\Models\Facility;
use App\Models\OpenPlayFeePayment;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $this->ownerRole = Role::where('name', 'owner')->first();

    $this->venue = Tenant::create([
        'name' => 'Harbor Courts',
        'slug' => 'harbor-courts',
        'business_email' => 'hello@harbor.test',
        'status' => 'active',
    ]);

    $this->owner = User::create([
        'name' => 'Owen Organizer',
        'email' => 'owen@harbor.test',
        'password' => Hash::make('Password123!'),
        'account_status' => 'active',
        'organizer_status' => 'approved',
        'organizer_approved_at' => now(),
    ]);

    TenantUser::create([
        'tenant_id' => $this->venue->id,
        'user_id' => $this->owner->id,
        'role_id' => $this->ownerRole->id,
        'status' => 'active',
    ]);

    $this->player = User::create([
        'name' => 'Paula Player',
        'email' => 'paula@player.test',
        'password' => Hash::make('Password123!'),
        'account_status' => 'active',
    ]);

    $facility = Facility::create([
        'tenant_id' => $this->venue->id,
        'name' => 'Harbor Center',
        'slug' => 'harbor-center',
        'address' => '1 Harbor Road',
        'city' => 'Cebu City',
        'is_active' => true,
    ]);

    $this->court1 = Court::create([
        'facility_id' => $facility->id,
        'tenant_id' => $this->venue->id,
        'name' => 'Court 1',
        'hourly_rate' => 400.00,
        'is_active' => true,
    ]);

    $this->club = Club::create([
        'tenant_id' => $this->venue->id,
        'creator_id' => $this->owner->id,
        'name' => 'Harbor Dinkers',
        'slug' => 'harbor-dinkers',
        'privacy' => 'public',
        'max_members' => 30,
    ]);

    ClubMember::create([
        'club_id' => $this->club->id,
        'user_id' => $this->owner->id,
        'role' => 'owner',
        'status' => 'active',
    ]);

    $this->payload = [
        'organizer_type' => 'venue',
        'organizer_id' => $this->venue->id,
        'venue_id' => $this->venue->id,
        'title' => 'Saturday Smash',
        'session_type' => 'open_play',
        'skill_level' => 'all',
        'starts_at' => now()->addDay()->toIso8601String(),
        'ends_at' => now()->addDay()->addHours(2)->toIso8601String(),
        'registration_deadline' => now()->addHours(20)->toIso8601String(),
        'capacity' => 8,
        'fee' => '100',
        'member_fee' => '50',
        'court_ids' => [$this->court1->id],
        'play_mode' => 'doubles',
    ];
});

// NOTE: the Sanctum request guard caches the first authenticated identity for
// every subsequent request within one test, so each test below acts as at most
// one authenticated user and passes headers explicitly per request.

it('saves the session date and start and end times in UTC and updates them', function (): void {
    $starts = now()->addDays(3)->setTime(10, 0, 0);
    $ends = $starts->copy()->addHours(2);
    $deadline = $starts->copy()->subHour();

    $created = $this->postJson('/api/v1/open-play', [
        ...$this->payload,
        'starts_at' => $starts->toIso8601String(),
        'ends_at' => $ends->toIso8601String(),
        'registration_deadline' => $deadline->toIso8601String(),
    ], apiToken($this->owner, 'store-time'))
        ->assertCreated()
        ->assertJsonPath('data.starts_at', $starts->copy()->utc()->toIso8601String())
        ->assertJsonPath('data.ends_at', $ends->copy()->utc()->toIso8601String());

    $session = OpenPlaySession::query()->findOrFail($created->json('data.id'));

    expect($session->getRawOriginal('starts_at'))->toBe($starts->copy()->utc()->format('Y-m-d H:i:s'))
        ->and($session->getRawOriginal('ends_at'))->toBe($ends->copy()->utc()->format('Y-m-d H:i:s'));

    $newStarts = now()->addDays(4)->setTime(12, 30, 0);
    $newEnds = $newStarts->copy()->addHours(3);
    $newDeadline = $newStarts->copy()->subHours(2);

    $this->patchJson("/api/v1/open-play/{$session->id}", [
        'starts_at' => $newStarts->toIso8601String(),
        'ends_at' => $newEnds->toIso8601String(),
        'registration_deadline' => $newDeadline->toIso8601String(),
    ], apiToken($this->owner, 'update-time'))
        ->assertOk()
        ->assertJsonPath('data.starts_at', $newStarts->copy()->utc()->toIso8601String())
        ->assertJsonPath('data.ends_at', $newEnds->copy()->utc()->toIso8601String());

    $fresh = $session->fresh();

    expect($fresh->getRawOriginal('starts_at'))->toBe($newStarts->copy()->utc()->format('Y-m-d H:i:s'))
        ->and($fresh->getRawOriginal('ends_at'))->toBe($newEnds->copy()->utc()->format('Y-m-d H:i:s'))
        ->and($fresh->getRawOriginal('registration_deadline'))->toBe($newDeadline->copy()->utc()->format('Y-m-d H:i:s'));
});

it('creates a session with v2 defaults and syncs courts', function (): void {
    $this->postJson('/api/v1/open-play', $this->payload, apiToken($this->owner, 'store'))
        ->assertCreated()
        ->assertJsonPath('data.title', 'Saturday Smash');

    $session = OpenPlaySession::query()->latest('id')->first();

    expect($session)->not->toBeNull()
        ->and($session->host_id)->toBe($this->owner->id)
        ->and($session->getRawOriginal('status'))->toBe('published')
        ->and($session->play_mode)->toBe('doubles')
        ->and($session->team_mode)->toBe('ad_hoc')
        ->and($session->courts()->pluck('courts.id'))->toContain($this->court1->id)
        ->and(AuditLog::query()->where('action', 'open_play.session.created')->exists())->toBeTrue();
});

it('blocks players from hosting venue sessions', function (): void {
    $this->postJson('/api/v1/open-play', $this->payload, apiToken($this->player, 'store-denied'))
        ->assertStatus(403);
});

it('keeps drafts hidden from visitors until published', function (): void {
    $session = OpenPlaySession::factory()->create([
        'tenant_id' => $this->venue->id,
        'host_id' => $this->owner->id,
        'status' => 'draft',
    ]);

    // Guests cannot see a draft.
    $this->getJson("/api/v1/open-play/{$session->id}")
        ->assertStatus(404);

    // ...and the index (hosted scope) shows it to the manager.
    $this->getJson('/api/v1/open-play?scope=hosted', apiToken($this->owner, 'index-draft'))
        ->assertOk()
        ->assertJsonCount(1, 'data');

    $this->postJson("/api/v1/open-play/{$session->id}/lifecycle", ['action' => 'publish'], apiToken($this->owner, 'publish'))
        ->assertOk()
        ->assertJsonPath('data.status', 'published');

    // Once published the session is publicly visible.
    $this->getJson("/api/v1/open-play/{$session->id}")
        ->assertOk()
        ->assertJsonPath('data.id', (string) $session->id);
});

it('walks a session through registration, check-in and ready stages', function (): void {
    $session = OpenPlaySession::factory()->create([
        'tenant_id' => $this->venue->id,
        'host_id' => $this->owner->id,
        'status' => 'draft',
    ]);

    $lifecycle = fn (string $action) => $this->postJson(
        "/api/v1/open-play/{$session->id}/lifecycle",
        ['action' => $action],
        apiToken($this->owner, 'lifecycle-'.$action),
    );

    $lifecycle('publish')->assertOk()->assertJsonPath('data.status', 'published');
    $lifecycle('open_registration')->assertOk()->assertJsonPath('data.status', 'registration_open');
    $lifecycle('open_check_in')->assertOk()->assertJsonPath('data.status', 'check_in_open');
    $lifecycle('mark_ready')->assertOk()->assertJsonPath('data.status', 'ready');

    // The detail payload exposes the v2 stage for the console's stage controls.
    $this->getJson("/api/v1/open-play/{$session->id}", apiToken($this->owner, 'stage-detail'))
        ->assertOk()
        ->assertJsonPath('data.lifecycle_stage', 'ready');

    // Illegal transition from ready: publish is draft-only.
    $lifecycle('publish')->assertStatus(422);
});

it('rejects an unknown lifecycle action', function (): void {
    $session = OpenPlaySession::factory()->create([
        'tenant_id' => $this->venue->id,
        'host_id' => $this->owner->id,
        'status' => 'draft',
    ]);

    $this->postJson("/api/v1/open-play/{$session->id}/lifecycle", ['action' => 'explode'], apiToken($this->owner, 'lifecycle-bad'))
        ->assertStatus(422);
});

it('blocks non-managers from the lifecycle endpoint', function (): void {
    $session = OpenPlaySession::factory()->create([
        'tenant_id' => $this->venue->id,
        'host_id' => $this->owner->id,
        'status' => 'draft',
    ]);

    $this->postJson("/api/v1/open-play/{$session->id}/lifecycle", ['action' => 'publish'], apiToken($this->player, 'lifecycle-denied'))
        ->assertStatus(403);
});

it('updates a session and guards capacity against registered players', function (): void {
    $session = OpenPlaySession::factory()->published()->create([
        'tenant_id' => $this->venue->id,
        'host_id' => $this->owner->id,
        'court_id' => $this->court1->id,
        'max_participants' => 8,
    ]);

    $this->patchJson("/api/v1/open-play/{$session->id}", [
        'venue_id' => $this->venue->id,
        'title' => 'Sunday Smash',
        'capacity' => 6,
        'court_ids' => [$this->court1->id],
    ], apiToken($this->owner, 'update'))
        ->assertOk()
        ->assertJsonPath('data.title', 'Sunday Smash');

    expect($session->fresh()->max_participants)->toBe(6)
        ->and($session->fresh()->title)->toBe('Sunday Smash');

    OpenPlayParticipant::factory()->count(6)->create([
        'open_play_session_id' => $session->id,
    ]);

    $this->patchJson("/api/v1/open-play/{$session->id}", [
        'venue_id' => $this->venue->id,
        'capacity' => 2,
    ], apiToken($this->owner, 'update-shrink'))
        ->assertStatus(422);
});

it('refuses session edits from non-managers', function (): void {
    $session = OpenPlaySession::factory()->published()->create([
        'tenant_id' => $this->venue->id,
        'host_id' => $this->owner->id,
    ]);

    $this->patchJson("/api/v1/open-play/{$session->id}", ['title' => 'Hacked'], apiToken($this->player, 'update-denied'))
        ->assertStatus(403);

    expect($session->fresh()->title)->not->toBe('Hacked');
});

it('deletes an upcoming session without money on record', function (): void {
    $session = OpenPlaySession::factory()->published()->create([
        'tenant_id' => $this->venue->id,
        'host_id' => $this->owner->id,
    ]);

    $this->deleteJson("/api/v1/open-play/{$session->id}", [], apiToken($this->owner, 'delete'))
        ->assertOk()
        ->assertJsonPath('data.deleted', true);

    expect(OpenPlaySession::query()->find($session->id))->toBeNull();
});

it('refuses session deletion from someone who does not run it', function (): void {
    $session = OpenPlaySession::factory()->published()->create([
        'tenant_id' => $this->venue->id,
        'host_id' => $this->owner->id,
    ]);

    $this->deleteJson("/api/v1/open-play/{$session->id}", [], apiToken($this->player, 'delete-denied'))
        ->assertStatus(403);

    expect(OpenPlaySession::query()->find($session->id))->not->toBeNull();
});

it('keeps sessions with money on record and asks the organizer to cancel', function (): void {
    $session = OpenPlaySession::factory()->published()->create([
        'tenant_id' => $this->venue->id,
        'host_id' => $this->owner->id,
    ]);

    $participant = OpenPlayParticipant::factory()->create([
        'open_play_session_id' => $session->id,
        'user_id' => $this->player->id,
    ]);

    OpenPlayFeePayment::create([
        'open_play_session_id' => $session->id,
        'open_play_participant_id' => $participant->id,
        'kind' => 'session_fee',
        'payer_id' => $this->player->id,
        'amount' => 150.00,
        'method' => 'cash',
        'received_by' => $this->owner->id,
        'received_at' => now(),
    ]);

    $this->deleteJson("/api/v1/open-play/{$session->id}", [], apiToken($this->owner, 'delete-money'))
        ->assertStatus(409);

    expect(OpenPlaySession::query()->find($session->id))->not->toBeNull();
});

it('cancels with a player-visible reason and writes the audit log', function (): void {
    $session = OpenPlaySession::factory()->published()->create([
        'tenant_id' => $this->venue->id,
        'host_id' => $this->owner->id,
    ]);

    $this->postJson("/api/v1/open-play/{$session->id}/cancel", [], apiToken($this->owner, 'cancel-no-reason'))
        ->assertStatus(422);

    $this->postJson("/api/v1/open-play/{$session->id}/cancel", ['reason' => 'Court maintenance'], apiToken($this->owner, 'cancel'))
        ->assertOk();

    $fresh = $session->fresh();

    expect($fresh->getRawOriginal('status'))->toBe('cancelled')
        ->and($fresh->status_reason)->toBe('Court maintenance')
        ->and(AuditLog::query()->where('action', 'open_play.session.cancelled')->exists())->toBeTrue();
});

it('refuses to cancel a completed session', function (): void {
    $session = OpenPlaySession::factory()->completed()->create([
        'tenant_id' => $this->venue->id,
        'host_id' => $this->owner->id,
    ]);

    $this->postJson("/api/v1/open-play/{$session->id}/cancel", ['reason' => 'Too late'], apiToken($this->owner, 'cancel-done'))
        ->assertStatus(409);
});

it('refuses to cancel from someone who does not run it', function (): void {
    $session = OpenPlaySession::factory()->published()->create([
        'tenant_id' => $this->venue->id,
        'host_id' => $this->owner->id,
    ]);

    $this->postJson("/api/v1/open-play/{$session->id}/cancel", ['reason' => 'Nope'], apiToken($this->player, 'cancel-denied'))
        ->assertStatus(403);
});

it('accepts a session for one hundred players and refuses more than two hundred', function (): void {
    $this->postJson('/api/v1/open-play', [
        ...$this->payload,
        'capacity' => 100,
    ], apiToken($this->owner, 'store-100'))
        ->assertCreated()
        ->assertJsonPath('data.capacity', 100);

    $this->postJson('/api/v1/open-play', [
        ...$this->payload,
        'capacity' => 201,
    ], apiToken($this->owner, 'store-201'))
        ->assertStatus(422)
        ->assertJsonPath('errors.capacity.0', 'Choose between 4 and 200 players.');
});

it('filters the session list by scope, level and search', function (): void {
    OpenPlaySession::factory()->published()->create([
        'tenant_id' => $this->venue->id,
        'host_id' => $this->owner->id,
        'title' => 'Advanced Drill Night',
        'skill_level' => 'advanced',
    ]);

    OpenPlaySession::factory()->published()->create([
        'tenant_id' => $this->venue->id,
        'host_id' => $this->owner->id,
        'title' => 'Beginner Mixer',
        'skill_level' => 'beginner',
    ]);

    $this->getJson('/api/v1/open-play?scope=hosted', apiToken($this->owner, 'index-hosted'))
        ->assertOk()
        ->assertJsonCount(2, 'data');

    // Public reads (no auth header) for the remaining filters.
    $this->getJson('/api/v1/open-play?scope=upcoming&level=advanced')
        ->assertOk()
        ->assertJsonCount(1, 'data');

    $this->getJson('/api/v1/open-play?scope=upcoming&search=drill')
        ->assertOk()
        ->assertJsonCount(1, 'data');

    $this->getJson('/api/v1/open-play?scope=maybe')
        ->assertStatus(422);
});
