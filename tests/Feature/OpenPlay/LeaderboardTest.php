<?php

use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Models\User;
use App\Services\OpenPlay\LeaderboardService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function leaderboardParticipant(OpenPlaySession $session, string $name): OpenPlayParticipant
{
    return OpenPlayParticipant::factory()->waiting()->create([
        'open_play_session_id' => $session->id,
        'user_id' => User::factory()->create(['name' => $name])->id,
    ]);
}

function completeLeaderboardMatch(OpenPlaySession $session, array $teamA, array $teamB, string $score): void
{
    $session->matches()->create([
        'team_a' => $teamA,
        'team_b' => $teamB,
        'status' => 'completed',
        'winner_side' => 0,
        'score' => $score,
        'ended_at' => now(),
    ]);
}

test('the leaderboard lists every registered participant, even with zero matches', function (): void {
    $session = OpenPlaySession::factory()->inProgress()->create();

    $winner = leaderboardParticipant($session, 'Winner One');
    $loser = leaderboardParticipant($session, 'Loser One');
    $idle = leaderboardParticipant($session, 'Never Played');
    $away = leaderboardParticipant($session, 'Went Home');

    $away->update(['participant_state' => 'withdrawn']);

    completeLeaderboardMatch($session, [$winner->id], [$loser->id], '11-5');

    $board = app(LeaderboardService::class)->build($session);

    expect($board['meta']['counts']['all'])->toBe(4)
        ->and(collect($board['entries'])->pluck('player.name')->all())
        ->toContain('Winner One', 'Loser One', 'Never Played', 'Went Home');

    $idleEntry = collect($board['entries'])->firstWhere('participant_id', (string) $idle->id);
    expect($idleEntry['games'])->toBe(0)
        ->and($idleEntry['wins'])->toBe(0)
        ->and($idleEntry['win_pct'])->toBe(0.0)
        ->and($idleEntry['points'])->toBe(0);
});

test('a win scores three points and a loss scores none by default', function (): void {
    $session = OpenPlaySession::factory()->inProgress()->create();

    $winner = leaderboardParticipant($session, 'Point Winner');
    $loser = leaderboardParticipant($session, 'Point Loser');

    completeLeaderboardMatch($session, [$winner->id], [$loser->id], '11-5');

    $entries = app(LeaderboardService::class)->entries($session);

    expect($entries[0]['player']['name'])->toBe('Point Winner')
        ->and($entries[0]['points'])->toBe(3)
        ->and($entries[0]['rank'])->toBe(1)
        ->and($entries[1]['points'])->toBe(0);
});

test('the ranking rule breaks ties by wins, then win rate, then point difference', function (): void {
    $entry = fn (string $id, int $points, int $wins, float $winPct, int $diff): array => [
        'participant_id' => $id,
        'player' => ['name' => "Player {$id}"],
        'points' => $points,
        'wins' => $wins,
        'win_pct' => $winPct,
        'point_diff' => $diff,
        'games' => 10,
        'losses' => 5,
    ];

    $ranked = app(LeaderboardService::class)->sortEntries(collect([
        $entry('a', 9, 3, 60.0, 1),
        $entry('b', 9, 2, 90.0, 20),
        $entry('c', 9, 3, 75.0, -2),
        $entry('d', 9, 3, 75.0, 8),
        $entry('e', 12, 1, 10.0, 0),
    ]), 'rank', 'desc')->values();

    expect($ranked->pluck('participant_id')->all())->toBe(['e', 'd', 'c', 'a', 'b']);
});

test('point differential breaks a tie after wins and win rate', function (): void {
    $session = OpenPlaySession::factory()->inProgress()->create();

    $close = leaderboardParticipant($session, 'Close Games');
    $big = leaderboardParticipant($session, 'Big Wins');
    $other = leaderboardParticipant($session, 'Other');

    completeLeaderboardMatch($session, [$close->id], [$other->id], '11-10');
    completeLeaderboardMatch($session, [$big->id], [$other->id], '11-0');

    $entries = app(LeaderboardService::class)->entries($session);

    expect($entries[0]['player']['name'])->toBe('Big Wins')
        ->and($entries[0]['point_diff'])->toBe(11)
        ->and($entries[1]['player']['name'])->toBe('Close Games')
        ->and($entries[1]['point_diff'])->toBe(1);
});

test('filters split the board by winners, losses and withdrawn players', function (): void {
    $session = OpenPlaySession::factory()->inProgress()->create();

    $winner = leaderboardParticipant($session, 'Winner');
    $loser = leaderboardParticipant($session, 'Loser');
    $away = leaderboardParticipant($session, 'Gone');
    leaderboardParticipant($session, 'Waiting Player');

    $away->update(['participant_state' => 'withdrawn']);
    completeLeaderboardMatch($session, [$winner->id], [$loser->id], '11-5');

    $service = app(LeaderboardService::class);

    expect($service->build($session, ['filter' => 'winners'])['meta']['total'])->toBe(1)
        ->and($service->build($session, ['filter' => 'losses'])['meta']['total'])->toBe(1)
        ->and($service->build($session, ['filter' => 'withdrawn'])['meta']['total'])->toBe(1)
        ->and($service->build($session, ['filter' => 'waiting'])['meta']['total'])->toBe(3)
        ->and($service->build($session)['meta']['counts']['all'])->toBe(4);
});

test('search matches a player name and keeps the real rank', function (): void {
    $session = OpenPlaySession::factory()->inProgress()->create();

    $top = leaderboardParticipant($session, 'Ada Lovelace');
    $low = leaderboardParticipant($session, 'Grace Hopper');

    completeLeaderboardMatch($session, [$top->id], [$low->id], '11-5');

    $board = app(LeaderboardService::class)->build($session, ['search' => 'hopper']);

    expect($board['meta']['total'])->toBe(1)
        ->and($board['entries'][0]['player']['name'])->toBe('Grace Hopper')
        ->and($board['entries'][0]['rank'])->toBe(2);
});

test('pagination returns one page and keeps every participant reachable', function (): void {
    $session = OpenPlaySession::factory()->inProgress()->create();

    foreach (range(1, 7) as $n) {
        leaderboardParticipant($session, "Player {$n}");
    }

    $service = app(LeaderboardService::class);
    $first = $service->build($session, ['per_page' => 3, 'page' => 1]);
    $last = $service->build($session, ['per_page' => 3, 'page' => 3]);

    expect($first['meta']['total'])->toBe(7)
        ->and($first['meta']['last_page'])->toBe(3)
        ->and($first['entries'])->toHaveCount(3)
        ->and($last['entries'])->toHaveCount(1)
        ->and($last['meta']['page'])->toBe(3);
});

test('a full session of one hundred players stays on four pages', function (): void {
    $session = OpenPlaySession::factory()->inProgress()->create();

    foreach (range(1, 100) as $n) {
        leaderboardParticipant($session, sprintf('Player %03d', $n));
    }

    $service = app(LeaderboardService::class);
    $first = $service->build($session);
    $last = $service->build($session, ['page' => 4]);
    $capped = $service->build($session, ['per_page' => 500]);

    expect($first['meta']['total'])->toBe(100)
        ->and($first['meta']['counts']['all'])->toBe(100)
        ->and($first['meta']['per_page'])->toBe(25)
        ->and($first['meta']['last_page'])->toBe(4)
        ->and($first['entries'])->toHaveCount(25)
        ->and($last['entries'])->toHaveCount(25)
        ->and($last['entries'][24]['rank'])->toBe(100)
        ->and($capped['meta']['per_page'])->toBe(LeaderboardService::MAX_PER_PAGE);
});

test('a caller can sort the board by wins', function (): void {
    $session = OpenPlaySession::factory()->inProgress()->create();

    $one = leaderboardParticipant($session, 'One Win');
    $two = leaderboardParticipant($session, 'Two Wins');
    $rival = leaderboardParticipant($session, 'Rival');

    completeLeaderboardMatch($session, [$one->id], [$rival->id], '11-5');
    completeLeaderboardMatch($session, [$two->id], [$rival->id], '11-6');
    completeLeaderboardMatch($session, [$two->id], [$rival->id], '11-7');

    $board = app(LeaderboardService::class)->build($session, ['sort' => 'wins']);

    expect($board['entries'][0]['player']['name'])->toBe('Two Wins')
        ->and($board['entries'][1]['player']['name'])->toBe('One Win');
});

test('configured playoff slots mark qualified and eliminated players', function (): void {
    $session = OpenPlaySession::factory()->inProgress()->create([
        'progression_config' => ['playoff_slots' => 2],
    ]);

    $a = leaderboardParticipant($session, 'Alpha');
    $b = leaderboardParticipant($session, 'Bravo');
    $c = leaderboardParticipant($session, 'Charlie');

    completeLeaderboardMatch($session, [$a->id], [$c->id], '11-5');
    completeLeaderboardMatch($session, [$b->id], [$c->id], '11-6');

    $service = app(LeaderboardService::class);

    expect($service->build($session, ['filter' => 'qualified'])['meta']['total'])->toBe(2)
        ->and($service->build($session, ['filter' => 'eliminated'])['meta']['total'])->toBe(1);
});

test('the leaderboard endpoint returns entries and filters for a viewer', function (): void {
    $session = OpenPlaySession::factory()->inProgress()->create();
    $viewer = User::factory()->create();

    $winner = leaderboardParticipant($session, 'Endpoint Winner');
    $loser = leaderboardParticipant($session, 'Endpoint Loser');
    completeLeaderboardMatch($session, [$winner->id], [$loser->id], '11-5');

    Sanctum::actingAs($viewer);

    $this->getJson("/api/v1/open-play/{$session->id}/leaderboard?filter=winners")
        ->assertOk()
        ->assertJsonPath('data.meta.total', 1)
        ->assertJsonPath('data.meta.counts.all', 2)
        ->assertJsonPath('data.entries.0.player.name', 'Endpoint Winner')
        ->assertJsonPath('data.entries.0.points', 3);
});

test('a draft session leaderboard stays hidden from other players', function (): void {
    $session = OpenPlaySession::factory()->create(['status' => 'draft']);
    $stranger = User::factory()->create();

    Sanctum::actingAs($stranger);

    $this->getJson("/api/v1/open-play/{$session->id}/leaderboard")->assertForbidden();
});
