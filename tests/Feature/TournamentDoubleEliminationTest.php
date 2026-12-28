<?php

use App\Models\Court;
use App\Models\PlayerProfile;
use App\Models\Tournament;
use App\Models\TournamentMatch;
use App\Models\TournamentParticipant;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->organizer = User::factory()->create(['account_status' => 'active', 'organizer_status' => 'approved']);
    $this->court = Court::factory()->create();
    $this->make = function (int $entries, array $changes = []): Tournament {
        $tournament = Tournament::factory()->create([
            'tenant_id' => $this->court->tenant_id,
            'organizer_id' => $this->organizer->id,
            'host_type' => 'personal',
            'host_id' => $this->organizer->id,
            'format' => 'double_elimination',
            'match_type' => 'singles',
            'court_ids' => [$this->court->id],
            'entry_fee' => 0,
            'max_teams' => 32,
            'status' => 'registration',
            ...$changes,
        ]);

        for ($i = 0; $i < $entries; $i++) {
            $user = User::factory()->create(['account_status' => 'active']);
            PlayerProfile::query()->create(['user_id' => $user->id, 'display_name' => $user->name, 'skill_level' => 'intermediate']);
            TournamentParticipant::query()->create(['tournament_id' => $tournament->id, 'user_id' => $user->id, 'status' => 'registered']);
        }

        $this->url = "/api/v1/tournaments/{$tournament->id}";
        $this->postJson("{$this->url}/start")->assertOk();

        return $tournament;
    };
    // Win one match for its first (0) or second (1) side.
    $this->win = function (TournamentMatch $slot, int $side): void {
        $this->postJson("{$this->url}/matches/{$slot->id}/result", [
            'winner_id' => $side === 0 ? $slot->participant1_id : $slot->participant2_id,
            'score' => $side === 0 ? '11-4' : '4-11',
        ])->assertOk();
    };
    $this->slot = fn (Tournament $tournament, string $side): ?TournamentMatch => TournamentMatch::query()
        ->where(['tournament_id' => $tournament->id, 'bracket_side' => $side])->first();
    // Play until the grand final has both sides and nothing else is left.
    $this->playToFinal = function (Tournament $tournament): void {
        while (($slot = TournamentMatch::query()
            ->where('tournament_id', $tournament->id)
            ->whereNotIn('bracket_side', ['grand_final', 'grand_final_reset'])
            ->whereNull('winner_id')->whereNotNull('match_id')->orderBy('id')->first()) !== null) {
            ($this->win)($slot, $slot->id % 2);
        }
    };
    $this->actingAs($this->organizer, 'sanctum');
});

test('everyone but the champion is out after two losses, whatever the field', function (int $entries): void {
    $tournament = ($this->make)($entries);
    ($this->playToFinal)($tournament);
    ($this->win)(($this->slot)($tournament, 'grand_final'), 0);

    $tournament->refresh();
    $played = TournamentMatch::query()->where('tournament_id', $tournament->id)->whereNotNull('match_id')->get();
    $losses = $played->countBy(fn (TournamentMatch $match): int => $match->winner_id === $match->participant1_id ? $match->participant2_id : $match->participant1_id);

    expect($tournament->status)->toBe('completed')
        // Two losses for each of the others, and none for the unbeaten champion.
        ->and($played)->toHaveCount(2 * $entries - 2)
        ->and($losses)->toHaveCount($entries - 1)
        ->and($losses->unique()->values()->all())->toBe([2])
        ->and($losses->has($tournament->champion_participant_id))->toBeFalse();
})->with([3, 4, 5, 6, 7, 8, 11, 16]);

test('the losers bracket winner has to win the grand final twice', function (): void {
    $tournament = ($this->make)(4);
    ($this->playToFinal)($tournament);
    $final = ($this->slot)($tournament, 'grand_final');
    ($this->win)($final, 1);
    $reset = ($this->slot)($tournament, 'grand_final_reset');

    expect($tournament->fresh()->status)->toBe('in_progress')
        ->and($reset)->match_id->not->toBeNull()
        ->and([$reset->participant1_id, $reset->participant2_id])->toBe([$final->participant1_id, $final->participant2_id]);

    ($this->win)($reset, 1);

    expect($tournament->fresh())->status->toBe('completed')
        ->champion_participant_id->toBe((int) $final->participant2_id)
        ->runner_up_participant_id->toBe((int) $final->participant1_id)
        ->third_place_participant_id->not->toBeNull();
    $this->getJson($this->url)
        ->assertJsonPath('data.podium.0.label', 'Champion')
        ->assertJsonCount(4, 'data.podium')
        ->assertJsonPath('data.leaderboard.0.qualification', 'champion');
});

test('a reset match that is not needed disappears', function (): void {
    $tournament = ($this->make)(4);
    ($this->playToFinal)($tournament);
    ($this->win)(($this->slot)($tournament, 'grand_final'), 0);

    expect(collect($this->getJson($this->url)->json('data.matches'))->pluck('bracket_side')->unique()->values()->all())
        ->toBe(['winners', 'losers', 'grand_final']);
});

test('without the reset one grand final decides', function (): void {
    $tournament = ($this->make)(4, ['grand_final_reset' => false]);
    ($this->playToFinal)($tournament);
    $final = ($this->slot)($tournament, 'grand_final');
    ($this->win)($final, 1);

    expect(($this->slot)($tournament, 'grand_final_reset'))->toBeNull()
        ->and($tournament->fresh())->status->toBe('completed')->champion_participant_id->toBe((int) $final->participant2_id);
});

test('a first loss keeps a team in and a second one puts it out', function (): void {
    $tournament = ($this->make)(4);
    $opening = TournamentMatch::query()->where(['tournament_id' => $tournament->id, 'bracket_side' => 'winners', 'round_number' => 1])->orderBy('id')->get();
    $opening->each(fn (TournamentMatch $slot) => ($this->win)($slot, 0));
    $standing = fn (int $entry): ?string => collect($this->getJson($this->url)->json('data.leaderboard'))->firstWhere('entry_id', (string) $entry)['qualification'];

    expect($standing((int) $opening[0]->participant2_id))->toBe('in');

    $losers = TournamentMatch::query()->where(['tournament_id' => $tournament->id, 'bracket_side' => 'losers', 'round_number' => 1])->sole();
    ($this->win)($losers, 0);

    expect($standing((int) $losers->participant2_id))->toBe('out')->and($standing((int) $losers->participant1_id))->toBe('in');
});

test('pools lead into a double elimination', function (): void {
    $tournament = ($this->make)(6, ['format' => 'pool_double_elimination', 'pools' => 2]);

    foreach (TournamentMatch::query()->where(['tournament_id' => $tournament->id, 'stage' => 'pool'])->get() as $slot) {
        ($this->win)($slot, 0);
    }

    expect(TournamentMatch::query()->where(['tournament_id' => $tournament->id, 'stage' => 'knockout'])->get()->countBy('bracket_side')->all())
        ->toBe(['winners' => 3, 'losers' => 2, 'grand_final' => 1, 'grand_final_reset' => 1]);

    ($this->playToFinal)($tournament);
    ($this->win)(($this->slot)($tournament, 'grand_final'), 0);

    expect($tournament->fresh()->status)->toBe('completed');
});

test('later rounds go to the court with the fewest matches waiting', function (): void {
    $second = Court::factory()->create(['tenant_id' => $this->court->tenant_id]);
    $tournament = ($this->make)(8, ['format' => 'single_elimination', 'court_ids' => [$this->court->id, $second->id]]);
    TournamentMatch::query()->where(['tournament_id' => $tournament->id, 'round_number' => 1])->get()->each(fn (TournamentMatch $slot) => ($this->win)($slot, 0));

    expect(TournamentMatch::query()->where(['tournament_id' => $tournament->id, 'round_number' => 2])->pluck('court_id')->sort()->values()->all())
        ->toBe([$this->court->id, $second->id]);
});
