<?php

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

    $this->players = collect([1, 2, 3])->map(fn (int $i) => User::create([
        'name' => "Player {$i}",
        'email' => "p{$i}@player.test",
        'password' => Hash::make('Password123!'),
        'account_status' => 'active',
    ]));
});

// NOTE: the Sanctum request guard caches the first authenticated identity for
// every subsequent request within one test, so each test below acts as a
// single authenticated player; extra participants come from factories.

it('registers a player for a published session', function (): void {
    $session = OpenPlaySession::factory()->published()->create([
        'tenant_id' => $this->venue->id,
        'host_id' => $this->owner->id,
        'max_participants' => 4,
        'fee' => 0,
    ]);

    $this->postJson("/api/v1/open-play/{$session->id}/register", [], apiToken($this->players[0], 'register'))
        ->assertCreated()
        ->assertJsonPath('message', 'Registered.');

    $participant = $session->participants()->first();

    expect($participant)->not->toBeNull()
        ->and($participant->user_id)->toBe($this->players[0]->id)
        ->and($participant->status)->toBe('registered')
        ->and($participant->fee_status)->toBe('free');
});

it('blocks organizers from registering through the player endpoint', function (): void {
    $session = OpenPlaySession::factory()->published()->create([
        'tenant_id' => $this->venue->id,
        'host_id' => $this->owner->id,
    ]);

    $this->postJson("/api/v1/open-play/{$session->id}/register", [], apiToken($this->owner, 'register-denied'))
        ->assertStatus(403)
        ->assertJsonPath('message', 'Only players can join open play sessions.');
});

it('rejects registration for drafts and after the deadline', function (): void {
    $draft = OpenPlaySession::factory()->create([
        'tenant_id' => $this->venue->id,
        'host_id' => $this->owner->id,
        'status' => 'draft',
    ]);

    $this->postJson("/api/v1/open-play/{$draft->id}/register", [], apiToken($this->players[0], 'register-draft'))
        ->assertStatus(409)
        ->assertJsonPath('message', "This session isn't open for registration.");

    $closed = OpenPlaySession::factory()->published()->create([
        'tenant_id' => $this->venue->id,
        'host_id' => $this->owner->id,
        'registration_deadline' => now()->subHour(),
    ]);

    $this->postJson("/api/v1/open-play/{$closed->id}/register", [], apiToken($this->players[0], 'register-closed'))
        ->assertStatus(409)
        ->assertJsonPath('message', 'Registration for this session has closed.');
});

it('prevents duplicate registration', function (): void {
    $session = OpenPlaySession::factory()->published()->create([
        'tenant_id' => $this->venue->id,
        'host_id' => $this->owner->id,
        'fee' => 0,
    ]);

    $this->postJson("/api/v1/open-play/{$session->id}/register", [], apiToken($this->players[0], 'register-first'))
        ->assertCreated();

    $this->postJson("/api/v1/open-play/{$session->id}/register", [], apiToken($this->players[0], 'register-again'))
        ->assertStatus(409)
        ->assertJsonPath('message', "You're already registered for this session.");
});

it('waitlists a player when the session is full', function (): void {
    $session = OpenPlaySession::factory()->published()->create([
        'tenant_id' => $this->venue->id,
        'host_id' => $this->owner->id,
        'max_participants' => 1,
        'fee' => 0,
    ]);

    // A seat already taken by someone else.
    OpenPlayParticipant::factory()->create([
        'open_play_session_id' => $session->id,
    ]);

    $this->postJson("/api/v1/open-play/{$session->id}/register", [], apiToken($this->players[0], 'register-full'))
        ->assertCreated()
        ->assertJsonPath('message', "You're on the waitlist (number 1).");

    $participant = $session->participants()->where('user_id', $this->players[0]->id)->first();

    expect($participant->status)->toBe('waitlisted')
        ->and($participant->waitlist_position)->toBe(1);
});

it('promotes the next waitlisted player after withdrawal and renumbers the rest', function (): void {
    $session = OpenPlaySession::factory()->published()->create([
        'tenant_id' => $this->venue->id,
        'host_id' => $this->owner->id,
        'max_participants' => 1,
        'fee' => 0,
    ]);

    // The seat holder who will withdraw.
    $mine = OpenPlayParticipant::factory()->create([
        'open_play_session_id' => $session->id,
        'user_id' => $this->players[0]->id,
    ]);

    // Two players waiting behind the freed seat.
    $waitlisted1 = OpenPlayParticipant::factory()->create([
        'open_play_session_id' => $session->id,
        'user_id' => $this->players[1]->id,
        'status' => 'waitlisted',
        'waitlist_position' => 1,
    ]);

    $waitlisted2 = OpenPlayParticipant::factory()->create([
        'open_play_session_id' => $session->id,
        'user_id' => $this->players[2]->id,
        'status' => 'waitlisted',
        'waitlist_position' => 2,
    ]);

    $this->postJson("/api/v1/open-play/{$session->id}/withdraw", [], apiToken($this->players[0], 'leave'))
        ->assertOk();

    expect($mine->fresh()->status)->toBe('cancelled')
        // The first waitlisted player is promoted into the freed seat.
        ->and($waitlisted1->fresh()->status)->toBe('registered')
        ->and($waitlisted1->fresh()->waitlist_position)->toBeNull()
        // The remaining waitlisted player is renumbered to 1.
        ->and($waitlisted2->fresh()->waitlist_position)->toBe(1);
});

it('blocks withdrawal for players who are not registered', function (): void {
    $session = OpenPlaySession::factory()->published()->create([
        'tenant_id' => $this->venue->id,
        'host_id' => $this->owner->id,
    ]);

    $this->postJson("/api/v1/open-play/{$session->id}/withdraw", [], apiToken($this->players[0], 'leave-nothing'))
        ->assertStatus(404)
        ->assertJsonPath('message', "You're not registered for this session.");
});

it('blocks withdrawal for players who already checked in', function (): void {
    $session = OpenPlaySession::factory()->published()->create([
        'tenant_id' => $this->venue->id,
        'host_id' => $this->owner->id,
    ]);

    OpenPlayParticipant::factory()->checkedIn()->create([
        'open_play_session_id' => $session->id,
        'user_id' => $this->players[0]->id,
    ]);

    $this->postJson("/api/v1/open-play/{$session->id}/withdraw", [], apiToken($this->players[0], 'leave-checked-in'))
        ->assertStatus(409)
        ->assertJsonPath('message', "You've already checked in. Ask the host if you need to leave.");
});

it('enforces the cancellation window for registered players', function (): void {
    $session = OpenPlaySession::factory()->published()->create([
        'tenant_id' => $this->venue->id,
        'host_id' => $this->owner->id,
        'fee' => 0,
        'starts_at' => now()->addHours(2),
        'ends_at' => now()->addHours(4),
    ]);

    OpenPlayParticipant::factory()->create([
        'open_play_session_id' => $session->id,
        'user_id' => $this->players[0]->id,
    ]);

    $this->postJson("/api/v1/open-play/{$session->id}/withdraw", [], apiToken($this->players[0], 'leave-late'))
        ->assertStatus(409)
        ->assertJsonPath('message', 'Cancellations closed 12 hours before the start. Message the host.');
});
