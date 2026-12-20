<?php

use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Models\OpenPlayTeam;
use App\Models\OpenPlayTeamMember;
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

    $this->session = OpenPlaySession::factory()->published()->create([
        'tenant_id' => $this->venue->id,
        'host_id' => $this->owner->id,
        'max_participants' => 4,
        'team_mode' => 'fixed_partners',
        'play_mode' => 'doubles',
    ]);

    $this->participants = collect([1, 2, 3, 4])->map(fn (int $i) => OpenPlayParticipant::factory()->create([
        'open_play_session_id' => $this->session->id,
        'user_id' => User::create([
            'name' => "Player {$i}",
            'email' => "tp{$i}@player.test",
            'password' => Hash::make('Password123!'),
            'account_status' => 'active',
        ])->id,
    ]));
});

it('registers a fixed-partner team from two registered participants', function (): void {
    $this->postJson("/api/v1/open-play/{$this->session->id}/teams", [
        'participant_ids' => [$this->participants[0]->id, $this->participants[1]->id],
    ], apiToken($this->owner, 'team-store'))
        ->assertCreated()
        ->assertJsonPath('data.name', 'Team 1')
        ->assertJsonCount(2, 'data.members');

    expect(OpenPlayTeam::query()->where('open_play_session_id', $this->session->id)->count())->toBe(1)
        ->and(OpenPlayTeamMember::query()->count())->toBe(2);
});

it('refuses duplicate players and unregistered participants', function (): void {
    $this->postJson("/api/v1/open-play/{$this->session->id}/teams", [
        'participant_ids' => [$this->participants[0]->id, $this->participants[0]->id],
    ], apiToken($this->owner, 'team-dup'))
        ->assertStatus(422);

    // Same player on a second team.
    $this->postJson("/api/v1/open-play/{$this->session->id}/teams", [
        'participant_ids' => [$this->participants[0]->id, $this->participants[1]->id],
    ], apiToken($this->owner, 'team-second'))
        ->assertCreated();

    $this->postJson("/api/v1/open-play/{$this->session->id}/teams", [
        'participant_ids' => [$this->participants[0]->id, $this->participants[2]->id],
    ], apiToken($this->owner, 'team-reuse'))
        ->assertStatus(422);
});

it('refuses teams that would exceed the session capacity', function (): void {
    // Two teams fill the 4-player capacity.
    $this->postJson("/api/v1/open-play/{$this->session->id}/teams", [
        'participant_ids' => [$this->participants[0]->id, $this->participants[1]->id],
    ], apiToken($this->owner, 'team-a'))
        ->assertCreated();

    $this->postJson("/api/v1/open-play/{$this->session->id}/teams", [
        'participant_ids' => [$this->participants[2]->id, $this->participants[3]->id],
    ], apiToken($this->owner, 'team-b'))
        ->assertCreated();

    $extra1 = OpenPlayParticipant::factory()->create([
        'open_play_session_id' => $this->session->id,
    ]);

    $extra2 = OpenPlayParticipant::factory()->create([
        'open_play_session_id' => $this->session->id,
    ]);

    $this->postJson("/api/v1/open-play/{$this->session->id}/teams", [
        'participant_ids' => [$extra1->id, $extra2->id],
    ], apiToken($this->owner, 'team-c'))
        ->assertStatus(409)
        ->assertJsonPath('message', 'Adding this team would exceed the session capacity.');
});

it('only works for fixed-partner sessions', function (): void {
    $adHoc = OpenPlaySession::factory()->published()->create([
        'tenant_id' => $this->venue->id,
        'host_id' => $this->owner->id,
        'team_mode' => 'ad_hoc',
    ]);

    $this->postJson("/api/v1/open-play/{$adHoc->id}/teams", [
        'participant_ids' => [1, 2],
    ], apiToken($this->owner, 'team-adhoc'))
        ->assertStatus(422)
        ->assertJsonPath('errors.team_mode.0', "This session doesn't use fixed partner teams.");
});

it('refuses team creation from non-managers', function (): void {
    $this->postJson("/api/v1/open-play/{$this->session->id}/teams", [
        'participant_ids' => [$this->participants[0]->id, $this->participants[1]->id],
    ], apiToken($this->player, 'team-denied'))
        ->assertStatus(403);
});

it('lists and removes teams before the session starts', function (): void {
    $team = OpenPlayTeam::create([
        'open_play_session_id' => $this->session->id,
        'name' => 'Smash Sisters',
        'seed' => 1,
    ]);

    OpenPlayTeamMember::create([
        'open_play_team_id' => $team->id,
        'open_play_participant_id' => $this->participants[0]->id,
    ]);
    OpenPlayTeamMember::create([
        'open_play_team_id' => $team->id,
        'open_play_participant_id' => $this->participants[1]->id,
    ]);

    $this->getJson("/api/v1/open-play/{$this->session->id}/teams")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.name', 'Smash Sisters');

    $this->deleteJson("/api/v1/open-play/{$this->session->id}/teams/{$team->id}", [], apiToken($this->owner, 'team-delete'))
        ->assertOk()
        ->assertJsonPath('data.deleted', true);

    expect(OpenPlayTeam::query()->find($team->id))->toBeNull()
        ->and(OpenPlayTeamMember::query()->where('open_play_team_id', $team->id)->count())->toBe(0);
});

it('locks teams once the session is running', function (): void {
    $live = OpenPlaySession::factory()->inProgress()->create([
        'tenant_id' => $this->venue->id,
        'host_id' => $this->owner->id,
        'team_mode' => 'fixed_partners',
    ]);

    $team = OpenPlayTeam::create([
        'open_play_session_id' => $live->id,
        'name' => 'Locked Pair',
    ]);

    $this->deleteJson("/api/v1/open-play/{$live->id}/teams/{$team->id}", [], apiToken($this->owner, 'team-live'))
        ->assertStatus(409);

    expect(OpenPlayTeam::query()->find($team->id))->not->toBeNull();
});
