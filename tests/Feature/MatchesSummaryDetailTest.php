<?php

use App\Models\GameMatch;
use App\Models\MatchPlayer;
use App\Models\OpenPlaySession;
use App\Models\Tenant;
use App\Models\Tournament;
use App\Models\TournamentMatch;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * Build a finished singles match for two players at a venue.
 *
 * @return array{0: GameMatch, 1: User, 2: User}
 */
function matchWithPlayers(array $attributes = []): array
{
    $tenant = Tenant::factory()->create();
    $playerA = User::factory()->create();
    $playerB = User::factory()->create();

    $match = GameMatch::create([
        'match_type' => 'singles',
        'category' => 'casual',
        'format' => ['target' => 11, 'win_by' => 2, 'best_of' => 1, 'scoring' => 'rally'],
        'status' => 'completed',
        'venue_id' => $tenant->id,
        'first_serving' => 0,
        'scorer_id' => $playerA->id,
        'created_by' => $playerA->id,
        'score' => '11-7',
        'winner_side' => 0,
        ...$attributes,
    ]);

    MatchPlayer::create(['match_id' => $match->id, 'user_id' => $playerA->id, 'side' => 0, 'position' => 0]);
    MatchPlayer::create(['match_id' => $match->id, 'user_id' => $playerB->id, 'side' => 1, 'position' => 0]);

    return [$match, $playerA, $playerB];
}

test('an open play match says which session it came from', function (): void {
    $session = OpenPlaySession::factory()->create();
    [$match, $player] = matchWithPlayers(['session_id' => $session->id, 'venue_id' => $session->tenant_id]);

    $row = $this->actingAs($player, 'sanctum')
        ->getJson('/api/v1/player/matches')
        ->assertOk()
        ->json('data.0');

    expect($row['id'])->toBe((string) $match->id)
        ->and($row['session'])->toBe(['id' => (string) $session->id, 'public_path' => $session->publicPath(), 'title' => $session->title])
        ->and($row['tournament'])->toBeNull();
});

test('a tournament match says the tournament and its round', function (): void {
    $tournament = Tournament::factory()->create(['name' => 'Mauban Summer Open']);
    [$match, $player] = matchWithPlayers([
        'category' => 'tournament',
        'venue_id' => $tournament->venue_id,
        'tournament_id' => $tournament->id,
    ]);

    TournamentMatch::create([
        'tournament_id' => $tournament->id,
        'match_id' => $match->id,
        'round_number' => 3,
        'match_number' => 1,
        'round_name' => 'Semi-final',
        'status' => 'completed',
    ]);

    $row = $this->actingAs($player, 'sanctum')
        ->getJson('/api/v1/player/matches')
        ->assertOk()
        ->json('data.0');

    expect($row['tournament'])->toBe([
        'id' => (string) $tournament->id,
        'name' => 'Mauban Summer Open',
        'stage' => 'Semi-final',
    ])
        ->and($row['session'])->toBeNull();
});

test('a match played outside any event has no session and no tournament', function (): void {
    [$match, $player] = matchWithPlayers();

    $row = $this->actingAs($player, 'sanctum')
        ->getJson('/api/v1/player/matches')
        ->assertOk()
        ->json('data.0');

    expect($row['id'])->toBe((string) $match->id)
        ->and($row['session'])->toBeNull()
        ->and($row['tournament'])->toBeNull();
});
