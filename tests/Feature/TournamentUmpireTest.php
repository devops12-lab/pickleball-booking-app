<?php

use App\Models\AppNotification;
use App\Models\Court;
use App\Models\GameMatch;
use App\Models\PlayerProfile;
use App\Models\Role;
use App\Models\TenantUser;
use App\Models\Tournament;
use App\Models\TournamentMatch;
use App\Models\TournamentParticipant;
use App\Models\UmpireAssignment;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

function tournamentPlayer(string $name): User
{
    $user = User::factory()->create(['name' => $name, 'account_status' => 'active']);
    PlayerProfile::query()->create(['user_id' => $user->id, 'display_name' => $name, 'skill_level' => 'intermediate']);

    return $user;
}

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->organizer = tournamentPlayer('Ona Organizer');
    $this->umpire = tournamentPlayer('Uma Umpire');
    $this->court = Court::factory()->create(['name' => 'Center Court']);
    TenantUser::query()->create([
        'tenant_id' => $this->court->tenant_id,
        'user_id' => $this->organizer->id,
        'role_id' => Role::query()->where('name', 'organizer')->firstOrFail()->id,
        'status' => 'active',
    ]);
    $this->tournament = Tournament::factory()->create([
        'tenant_id' => $this->court->tenant_id,
        'organizer_id' => $this->organizer->id,
        'host_type' => 'personal',
        'host_id' => $this->organizer->id,
        'name' => 'Dink Cup',
        'format' => 'single_elimination',
        'match_type' => 'singles',
        'court_ids' => [$this->court->id],
        'entry_fee' => 0,
        'max_teams' => 8,
        'status' => 'registration',
    ]);

    foreach (['Al One', 'Bo Two', 'Cy Three', 'Di Four'] as $name) {
        TournamentParticipant::query()->create([
            'tournament_id' => $this->tournament->id,
            'user_id' => tournamentPlayer($name)->id,
            'status' => 'registered',
        ]);
    }

    $this->url = "/api/v1/tournaments/{$this->tournament->id}";
    $this->umpireUrl = "{$this->url}/courts/{$this->court->id}/umpire";
    $this->actingAs($this->organizer, 'sanctum');
    $this->readyNotices = fn () => AppNotification::query()
        ->where('user_id', $this->umpire->id)
        ->where('type', 'umpire_match_ready');
});

test('the court\'s umpire scores every tournament match on it, one notice at a time', function (): void {
    $this->patchJson($this->umpireUrl, ['umpire_id' => $this->umpire->id])
        ->assertOk()
        ->assertJsonPath('data.courts.0.umpire.name', 'Uma Umpire');
    $this->postJson("{$this->url}/start")->assertOk();

    expect(GameMatch::query()->where('tournament_id', $this->tournament->id)->pluck('scorer_id')->unique()->all())->toBe([$this->umpire->id])
        ->and(($this->readyNotices)()->count())->toBe(1)
        ->and(($this->readyNotices)()->first()->body)->toContain('Center Court', 'Dink Cup', 'tournament');

    $semifinals = TournamentMatch::query()->where('tournament_id', $this->tournament->id)->where('round_number', 1)->orderBy('match_number')->get();

    foreach ($semifinals as $index => $slot) {
        $this->postJson("{$this->url}/matches/{$slot->id}/result", ['winner_id' => $slot->participant1_id, 'score' => '11-4, 11-6'])->assertOk();

        // The second semifinal, then the final.
        expect(($this->readyNotices)()->count())->toBe($index + 2);
    }

    $final = TournamentMatch::query()->where('tournament_id', $this->tournament->id)->where('round_number', 2)->sole();

    expect($final->game->scorer_id)->toBe($this->umpire->id);

    $this->postJson("{$this->url}/matches/{$final->id}/result", ['winner_id' => $final->participant1_id, 'score' => '11-4, 11-6'])->assertOk();

    expect(UmpireAssignment::query()->sole())
        ->status->toBe(UmpireAssignment::STATUS_ENDED)
        ->end_reason->toBe(UmpireAssignment::ENDED_COMPLETED);
});

test('replacing a tournament umpire hands over only unfinished matches', function (): void {
    $second = tournamentPlayer('Rey Relief');
    $this->patchJson($this->umpireUrl, ['umpire_id' => $this->umpire->id])->assertOk();
    $this->postJson("{$this->url}/start")->assertOk();
    $slot = TournamentMatch::query()->where('tournament_id', $this->tournament->id)->where('round_number', 1)->orderBy('match_number')->first();
    $this->postJson("{$this->url}/matches/{$slot->id}/result", ['winner_id' => $slot->participant1_id, 'score' => '11-4, 11-6'])->assertOk();

    $this->patchJson($this->umpireUrl, ['umpire_id' => $second->id])
        ->assertOk()
        ->assertJsonPath('data.courts.0.umpire.name', 'Rey Relief')
        ->assertJsonPath('data.history.1.end_reason', 'replaced');

    $open = GameMatch::query()->where('tournament_id', $this->tournament->id)->where('status', 'scheduled')->pluck('scorer_id');

    expect($slot->game->fresh()->scorer_id)->toBe($this->umpire->id)
        ->and($open->unique()->all())->toBe([$second->id]);

    $this->patchJson($this->umpireUrl, ['umpire_id' => null])->assertOk()->assertJsonPath('data.courts.0.umpire', null);

    expect(GameMatch::query()->where('tournament_id', $this->tournament->id)->where('status', 'scheduled')->pluck('scorer_id')->unique()->all())
        ->toBe([$this->organizer->id]);
});

test('the umpire page shows tournament matches', function (): void {
    $this->patchJson($this->umpireUrl, ['umpire_id' => $this->umpire->id])->assertOk();
    $this->postJson("{$this->url}/start")->assertOk();

    $this->actingAs($this->umpire, 'sanctum')
        ->getJson('/api/v1/umpire/assignments')
        ->assertOk()
        ->assertJsonPath('data.active.0.event_type', 'tournament')
        ->assertJsonPath('data.active.0.court_name', 'Center Court')
        ->assertJsonPath('data.active.0.current.state', 'ready')
        ->assertJsonCount(1, 'data.active.0.upcoming');
});

test('only the organizers manage tournament umpires, on the tournament\'s courts', function (): void {
    $elsewhere = Court::factory()->create();

    $this->patchJson("{$this->url}/courts/{$elsewhere->id}/umpire", ['umpire_id' => $this->umpire->id])->assertNotFound();

    $this->actingAs($this->umpire, 'sanctum');
    $this->patchJson($this->umpireUrl, ['umpire_id' => $this->umpire->id])->assertForbidden();
    $this->getJson("{$this->url}/umpires")->assertForbidden();
    $this->getJson("{$this->url}/umpires/candidates")->assertForbidden();
});

test('a finished tournament takes no new umpires', function (): void {
    $this->tournament->update(['status' => 'completed']);

    $this->patchJson($this->umpireUrl, ['umpire_id' => $this->umpire->id])->assertConflict();

    expect(UmpireAssignment::query()->count())->toBe(0);
});

test('the umpire search names each role, and leaves out accounts that are not set up', function (): void {
    $worker = function (string $name, string $role, string $status = 'active'): void {
        TenantUser::query()->create([
            'tenant_id' => $this->court->tenant_id,
            'user_id' => User::factory()->create(['name' => $name, 'account_status' => 'active'])->id,
            'role_id' => Role::query()->where('name', $role)->firstOrFail()->id,
            'status' => $status,
        ]);
    };
    $worker('Zed Admin', 'admin');
    $worker('Zed Former', 'staff', 'inactive');
    $worker('Zed Owner', 'owner');
    $worker('Zed Staff', 'staff');
    User::factory()->create(['name' => 'Zed Approved', 'account_status' => 'active'])->forceFill(['organizer_status' => 'approved'])->save();
    User::factory()->create(['name' => 'Zed Pending', 'account_status' => 'active'])->forceFill(['signup_intent' => User::SIGNUP_INTENT_OWNER])->save();
    User::factory()->create(['name' => 'Zed Suspended', 'account_status' => 'suspended']);
    $this->actingAs($this->organizer, 'sanctum');

    $found = $this->getJson("{$this->url}/umpires/candidates?search=Zed")->assertOk()->json('data');

    expect(array_column($found, 'role_label', 'name'))->toBe([
        'Zed Admin' => 'Admin',
        'Zed Approved' => 'Organizer',
        'Zed Former' => 'Player',
        'Zed Owner' => 'Owner',
        'Zed Staff' => 'Staff',
    ]);
});

test('the umpire search asks the database no more for twenty people than for five', function (): void {
    $this->actingAs($this->organizer, 'sanctum');
    $count = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson("{$this->url}/umpires/candidates")->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    $count();
    $few = $count();
    foreach (range(1, 15) as $number) {
        tournamentPlayer("Extra {$number}");
    }

    expect($count())->toBeLessThanOrEqual($few);
});
