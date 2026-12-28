<?php

use App\Models\GameMatch;
use App\Models\MatchRatingChange;
use App\Models\Role;
use App\Models\TenantUser;
use App\Models\Tournament;
use App\Models\TournamentMatch;
use App\Models\TournamentParticipant;
use App\Models\User;
use App\Support\Compat\CompetitionView;
use App\Support\Compat\TournamentDraw;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function outsideTournament(string $format, int $entries): Tournament
{
    $organizer = User::factory()->create(['account_status' => 'active']);
    $tournament = Tournament::factory()->create([
        'organizer_id' => $organizer->id,
        'host_type' => 'personal',
        'host_id' => $organizer->id,
        'format' => $format,
        'match_type' => 'singles',
        'description' => 'Test draw',
        'entry_fee' => 0,
        'max_teams' => 16,
        'status' => 'registration',
    ]);

    for ($seed = 1; $seed <= $entries; $seed++) {
        TournamentParticipant::query()->create([
            'tournament_id' => $tournament->id,
            'user_id' => User::factory()->create()->id,
            'rating' => 1500 - $seed,
            'status' => 'confirmed',
        ]);
    }

    return $tournament;
}

/** The draw the app itself makes, where every slot has a live match. */
function drawnTournament(int $entries): Tournament
{
    $tournament = outsideTournament('single_elimination', $entries);
    TournamentDraw::build($tournament, $tournament->participants()->with(['user', 'partner'])->get());
    $tournament->update(['status' => 'in_progress']);

    return $tournament->fresh();
}

function sendTournamentResult(object $test, Tournament $tournament, TournamentMatch $slot, int $side, array $extra = []): mixed
{
    return $test->actingAs($tournament->organizer, 'sanctum')
        ->postJson("/api/v1/tournaments/{$tournament->id}/matches/{$slot->id}/result", [
            'winner_id' => $side === 0 ? $slot->participant1_id : $slot->participant2_id,
            'score' => $side === 0 ? '11-5' : '5-11',
            ...$extra,
        ]);
}

function openingSlot(Tournament $tournament): TournamentMatch
{
    return TournamentMatch::query()
        ->where('tournament_id', $tournament->id)
        ->where('round_number', 1)
        ->whereNotNull('participant1_id')
        ->whereNotNull('participant2_id')
        ->orderBy('id')
        ->firstOrFail();
}

test('a result on a drawn match finishes its live match and creates the next one', function (): void {
    $tournament = drawnTournament(4);
    $slots = TournamentMatch::query()->where('tournament_id', $tournament->id)->where('round_number', 1)->get();

    foreach ($slots as $slot) {
        sendTournamentResult($this, $tournament, $slot, 0)->assertOk();
    }

    $final = TournamentMatch::query()->findOrFail($slots[0]->next_match_id);
    expect(GameMatch::query()->findOrFail($slots[0]->match_id))
        ->status->toBe('completed')->winner_side->toBe(0)->score->toBe('11-5')
        ->and($final->match_id)->not->toBeNull()
        ->and([$final->participant1_id, $final->participant2_id])->toBe($slots->pluck('participant1_id')->all());
});

test('a walkover moves the winner on without changing player ratings', function (): void {
    $tournament = drawnTournament(4);
    $slot = openingSlot($tournament);

    sendTournamentResult($this, $tournament, $slot, 1, ['walkover' => true, 'score' => null])->assertOk();

    expect($slot->fresh())->status->toBe('walkover')->winner_id->toBe($slot->participant2_id)
        ->and(GameMatch::query()->findOrFail($slot->match_id)->status)->toBe('voided')
        ->and(MatchRatingChange::query()->where('match_id', $slot->match_id)->exists())->toBeFalse()
        ->and(TournamentMatch::query()->findOrFail($slot->next_match_id)->participant1_id)->toBe($slot->participant2_id);
});

test('a rated live result keeps its winner but accepts a corrected score', function (): void {
    $tournament = drawnTournament(4);
    $slot = openingSlot($tournament);
    sendTournamentResult($this, $tournament, $slot, 0)->assertOk();

    sendTournamentResult($this, $tournament, $slot, 1, ['is_correction' => true])->assertConflict();
    sendTournamentResult($this, $tournament, $slot, 0, ['is_correction' => true, 'score' => '11-7'])->assertOk();

    expect($slot->fresh())->winner_id->toBe($slot->participant1_id)->score->toBe('11-7')
        ->and(GameMatch::query()->findOrFail($slot->match_id)->score)->toBe('11-7');
});

test('a winner can be corrected until the next match starts', function (): void {
    $tournament = outsideTournament('single_elimination', 4);
    $this->actingAs($tournament->organizer, 'sanctum')->postJson("/api/v1/tournaments/{$tournament->id}/bracket/generate")->assertOk();
    $slot = openingSlot($tournament);
    sendTournamentResult($this, $tournament, $slot, 0)->assertOk();

    sendTournamentResult($this, $tournament, $slot, 1, ['is_correction' => true])->assertOk();

    $next = TournamentMatch::query()->findOrFail($slot->fresh()->next_match_id);
    expect($next->participant1_id)->toBe($slot->participant2_id);

    $next->update(['status' => 'in_progress']);
    sendTournamentResult($this, $tournament, $slot, 0, ['is_correction' => true])
        ->assertConflict();
    expect($next->fresh()->participant1_id)->toBe($slot->participant2_id)
        ->and($slot->fresh()->winner_id)->toBe($slot->participant2_id);
});

test('a disputed result cannot change its winner after the next match was played', function (): void {
    $tournament = outsideTournament('single_elimination', 4);
    $this->actingAs($tournament->organizer, 'sanctum')->postJson("/api/v1/tournaments/{$tournament->id}/bracket/generate")->assertOk();
    $slots = TournamentMatch::query()->where('tournament_id', $tournament->id)->where('round_number', 1)->get();
    $slots->each(fn (TournamentMatch $slot) => sendTournamentResult($this, $tournament, $slot, 0)->assertOk());
    sendTournamentResult($this, $tournament, TournamentMatch::query()->findOrFail($slots[0]->next_match_id), 0)->assertOk();
    $this->postJson("/api/v1/tournaments/{$tournament->id}/matches/{$slots[0]->id}/dispute", ['reason' => 'Wrong side entered'])->assertOk();

    sendTournamentResult($this, $tournament, $slots[0], 1)->assertConflict();

    expect($tournament->fresh()->champion_participant_id)->toBe($slots[0]->participant1_id);
});

test('drawing again removes the unplayed live matches of the old draw', function (): void {
    $tournament = drawnTournament(4);

    $this->actingAs($tournament->organizer, 'sanctum')
        ->postJson("/api/v1/tournaments/{$tournament->id}/bracket/generate", ['confirm_regenerate' => true])
        ->assertOk();

    expect(GameMatch::query()->where('tournament_id', $tournament->id)->count())->toBe(0);
});

test('drawing again is refused while a live match is being scored', function (): void {
    $tournament = drawnTournament(4);
    GameMatch::query()->whereKey(openingSlot($tournament)->match_id)->update(['status' => 'in_progress']);

    $this->actingAs($tournament->organizer, 'sanctum')
        ->postJson("/api/v1/tournaments/{$tournament->id}/bracket/generate", ['confirm_regenerate' => true])
        ->assertConflict();
});

test('tournament double elimination crowns a champion for every entry count', function (int $entries, int $side): void {
    $tournament = outsideTournament('double_elimination', $entries);
    $this->actingAs($tournament->organizer, 'sanctum')->postJson("/api/v1/tournaments/{$tournament->id}/bracket/generate")->assertOk();

    for ($played = 0; $played < 30; $played++) {
        $slot = TournamentMatch::query()->where('tournament_id', $tournament->id)
            ->whereNull('winner_id')->whereNotNull('participant1_id')->whereNotNull('participant2_id')
            ->orderBy('id')->first();

        if ($slot === null) {
            break;
        }

        sendTournamentResult($this, $tournament, $slot, $side)->assertOk();
    }

    expect($tournament->fresh())->status->toBe('completed')->champion_participant_id->not->toBeNull()
        ->and($played)->toBe(2 * $entries - 2);
})->with([2, 3, 4, 5, 6, 7, 8])->with(['first side wins' => 0, 'second side wins' => 1]);

test('venue staff cannot run the draw of an outside organizer', function (): void {
    $tournament = drawnTournament(4);
    $staff = User::factory()->create(['account_status' => 'active']);
    TenantUser::query()->create([
        'tenant_id' => $tournament->tenant_id,
        'user_id' => $staff->id,
        'role_id' => Role::query()->firstOrCreate(['name' => 'staff'], ['label' => 'Staff'])->id,
        'status' => 'active',
    ]);
    $slot = openingSlot($tournament);

    $this->actingAs($staff, 'sanctum');

    $this->postJson("/api/v1/tournaments/{$tournament->id}/bracket/generate", ['confirm_regenerate' => true])->assertForbidden();
    $this->postJson("/api/v1/tournaments/{$tournament->id}/matches/{$slot->id}/result", ['winner_id' => $slot->participant1_id, 'score' => '11-5'])->assertForbidden();
    $this->postJson("/api/v1/matches/{$slot->match_id}/start")->assertForbidden();
});

test('a personal host id that equals a venue id gives that venue no control', function (): void {
    $tournament = outsideTournament('single_elimination', 2);
    $staff = User::factory()->create(['account_status' => 'active']);
    TenantUser::query()->create([
        'tenant_id' => $tournament->tenant_id,
        'user_id' => $staff->id,
        'role_id' => Role::query()->firstOrCreate(['name' => 'owner'], ['label' => 'Owner'])->id,
        'status' => 'active',
    ]);
    $tournament->update(['host_id' => $tournament->tenant_id]);

    expect(CompetitionView::canManage($tournament, $staff->id))->toBeFalse();
});
