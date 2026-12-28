<?php

use App\Enums\CompetitionStage;
use App\Enums\MatchLifecycleStatus;
use App\Models\AppNotification;
use App\Models\Court;
use App\Models\GameMatch;
use App\Models\MatchResultSubmission;
use App\Models\OpenPlayCourtAllocation;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Models\PlayerStatistic;
use App\Models\Role;
use App\Models\TenantUser;
use App\Models\User;
use App\Services\OpenPlay\PlayoffBracketEngine;
use App\Services\OpenPlay\PlayoffTeamGenerator;
use App\Services\OpenPlay\PostMatchProcessor;
use App\Services\OpenPlay\QualificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * A session with one match being scored live by an umpire.
 *
 * @return array{session: OpenPlaySession, match: OpenPlayMatch, game: GameMatch, host: User, umpire: User, winner: User, loser: User}
 */
function liveUmpiredMatch(object $test): array
{
    $host = User::factory()->create(['account_status' => 'active']);
    $umpire = User::factory()->create(['account_status' => 'active']);
    $session = OpenPlaySession::factory()->inProgress()->create([
        'organizer_type' => 'personal',
        'organizer_id' => $host->id,
        'host_id' => $host->id,
        'play_mode' => 'singles',
        'automation_mode' => 'manual',
    ]);
    [$first, $second] = OpenPlayParticipant::factory()->count(2)->checkedIn()->create(['open_play_session_id' => $session->id]);
    $match = $session->matches()->create([
        'court_id' => $session->court_id,
        'team_a' => [$first->id],
        'team_b' => [$second->id],
        'status' => 'generated',
        'scoring_mode' => 'live_scorer',
        'scorer_user_id' => $umpire->id,
    ]);
    OpenPlayCourtAllocation::factory()->inPlay()->create([
        'open_play_session_id' => $session->id,
        'court_id' => $session->court_id,
        'current_match_id' => $match->id,
        'scoring_mode' => 'live_scorer',
        'scorer_user_id' => $umpire->id,
    ]);

    $gameId = $test->actingAs($host, 'sanctum')
        ->postJson("/api/v1/open-play/{$session->id}/matches/{$match->id}/start")
        ->assertOk()
        ->json('data.game_match_id');

    return [
        'session' => $session,
        'match' => $match,
        'game' => GameMatch::query()->findOrFail((int) $gameId),
        'host' => $host,
        'umpire' => $umpire,
        'winner' => $first->user,
        'loser' => $second->user,
    ];
}

function playoffSession(int $teams, string $format, array $config = []): OpenPlaySession
{
    $host = User::factory()->create(['account_status' => 'active']);
    $session = OpenPlaySession::factory()->inProgress()->create([
        'organizer_type' => 'personal',
        'organizer_id' => $host->id,
        'host_id' => $host->id,
        'play_mode' => 'doubles',
        'max_participants' => 32,
        'playoff_config' => [
            'enabled' => true,
            'qualify_count' => $teams * 2,
            'pairing_strategy' => 'ranked',
            'format' => $format,
            'grand_final_reset' => false,
            ...$config,
        ],
    ]);
    OpenPlayParticipant::factory()->count($teams * 2)->checkedIn()->create(['open_play_session_id' => $session->id]);
    app(QualificationService::class)->freezeStandings($session, $host->id);
    app(PlayoffTeamGenerator::class)->generateTeams($session->fresh(), 'ranked', $host->id);
    app(PlayoffBracketEngine::class)->generateBracket($session->fresh(), $host->id);

    return $session->fresh();
}

function playPlayoffsToTheEnd(OpenPlaySession $session, int $winnerSide): void
{
    for ($round = 0; $round < 40; $round++) {
        $ready = $session->matches()->where('stage', 'playoff')->get()
            ->filter(fn (OpenPlayMatch $match): bool => ! $match->status->isTerminal()
                && ! empty($match->team_a) && ! empty($match->team_b));

        if ($ready->isEmpty()) {
            return;
        }

        foreach ($ready as $match) {
            $match->fresh()->fill([
                'score' => $winnerSide === 0 ? '11-5' : '5-11',
                'winner_side' => $winnerSide,
                'status' => 'completed',
                'ended_at' => now(),
            ])->save();
            app(PostMatchProcessor::class)->process($match->fresh(), (int) $session->host_id);
        }
    }
}

test('a different result for a finished match is refused with 409 and changes nothing', function (): void {
    ['session' => $session, 'match' => $match, 'host' => $host] = liveUmpiredMatch($this);
    $url = "/api/v1/open-play/{$session->id}/matches/{$match->id}/complete";
    $this->actingAs($host, 'sanctum')->postJson($url, ['team_a_score' => 11, 'team_b_score' => 5])->assertOk();

    $response = $this->postJson($url, ['team_a_score' => 3, 'team_b_score' => 11]);

    $response->assertConflict()->assertJsonPath('message', 'This match already has a final result (11-5).');
    expect($match->fresh())->score->toBe('11-5')->winner_side->toBe(0);
});

test('sending the same result again succeeds and counts the game once', function (): void {
    ['session' => $session, 'match' => $match, 'host' => $host] = liveUmpiredMatch($this);
    $url = "/api/v1/open-play/{$session->id}/matches/{$match->id}/complete";
    $this->actingAs($host, 'sanctum')->postJson($url, ['team_a_score' => 11, 'team_b_score' => 5])->assertOk();

    $this->postJson($url, ['team_a_score' => 11, 'team_b_score' => 5])
        ->assertOk()
        ->assertJsonPath('message', 'This result was already recorded.');
    $this->postJson($url)->assertOk();

    expect($session->participants()->pluck('games_played')->all())->toBe([1, 1]);
});

test('a finished match cannot be cancelled', function (): void {
    ['session' => $session, 'match' => $match, 'host' => $host] = liveUmpiredMatch($this);
    $this->actingAs($host, 'sanctum')
        ->postJson("/api/v1/open-play/{$session->id}/matches/{$match->id}/complete", ['team_a_score' => 11, 'team_b_score' => 5])
        ->assertOk();

    $this->postJson("/api/v1/open-play/{$session->id}/matches/{$match->id}/cancel")->assertConflict();

    expect($match->fresh()->status)->toBe(MatchLifecycleStatus::Completed);
});

test('the host result closes the umpire live match with the same score', function (): void {
    ['session' => $session, 'match' => $match, 'game' => $game, 'host' => $host, 'winner' => $winner] = liveUmpiredMatch($this);

    $this->actingAs($host, 'sanctum')
        ->postJson("/api/v1/open-play/{$session->id}/matches/{$match->id}/complete", ['team_a_score' => 11, 'team_b_score' => 5])
        ->assertOk();

    expect($game->fresh())->status->toBe('completed')->score->toBe('11-5')->winner_side->toBe(0)
        ->and(PlayerStatistic::query()->where('user_id', $winner->id)->value('matches_won'))->toBe(1);
});

test('an umpire score that differs from the host result is kept for review and the host is told once', function (): void {
    ['session' => $session, 'match' => $match, 'game' => $game, 'host' => $host, 'umpire' => $umpire] = liveUmpiredMatch($this);
    $this->actingAs($host, 'sanctum')
        ->postJson("/api/v1/open-play/{$session->id}/matches/{$match->id}/complete", ['team_a_score' => 11, 'team_b_score' => 5])
        ->assertOk();
    $submit = fn () => $this->actingAs($umpire, 'sanctum')
        ->postJson("/api/v1/matches/{$game->id}/submit-result", ['winner' => 1, 'score' => '4-11']);

    $submit()->assertConflict()->assertJsonPath(
        'message',
        'The host already recorded 11-5 for this match. Your score was sent to the host to check.',
    );
    $submit()->assertConflict();

    $submission = MatchResultSubmission::query()->sole();
    expect($submission)
        ->submitted_by->toBe($umpire->id)
        ->score->toBe('4-11')
        ->winner_side->toBe(1)
        ->recorded_score->toBe('11-5')
        ->status->toBe('pending')
        ->and($match->fresh()->score)->toBe('11-5')
        ->and(AppNotification::query()->where('user_id', $host->id)->where('type', 'result_conflict')->count())->toBe(1);
});

test('an umpire score equal to the host result needs no review', function (): void {
    ['session' => $session, 'match' => $match, 'game' => $game, 'host' => $host, 'umpire' => $umpire] = liveUmpiredMatch($this);
    $this->actingAs($host, 'sanctum')
        ->postJson("/api/v1/open-play/{$session->id}/matches/{$match->id}/complete", ['team_a_score' => 11, 'team_b_score' => 5])
        ->assertOk();

    $this->actingAs($umpire, 'sanctum')
        ->postJson("/api/v1/matches/{$game->id}/submit-result", ['winner' => 0, 'score' => '11-5'])
        ->assertOk();

    expect(MatchResultSubmission::query()->count())->toBe(0);
});

test('a host who records another winner than the umpire keeps the umpire score and moves the totals', function (): void {
    ['session' => $session, 'match' => $match, 'game' => $game, 'host' => $host, 'umpire' => $umpire, 'winner' => $winner, 'loser' => $loser] = liveUmpiredMatch($this);
    $this->actingAs($umpire, 'sanctum')
        ->postJson("/api/v1/matches/{$game->id}/submit-result", ['winner' => 1, 'score' => '4-11'])
        ->assertOk();

    $this->actingAs($host, 'sanctum')
        ->postJson("/api/v1/open-play/{$session->id}/matches/{$match->id}/complete", ['team_a_score' => 11, 'team_b_score' => 5])
        ->assertOk();

    expect(MatchResultSubmission::query()->sole())
        ->status->toBe('overridden')->score->toBe('4-11')->submitted_by->toBe($umpire->id)
        ->and($game->fresh())->score->toBe('11-5')->winner_side->toBe(0)
        ->and(PlayerStatistic::query()->where('user_id', $winner->id)->first())->matches_won->toBe(1)->matches_lost->toBe(0)
        ->and(PlayerStatistic::query()->where('user_id', $loser->id)->first())->matches_won->toBe(0)->matches_lost->toBe(1);
});

test('a removed umpire can no longer score or submit', function (string $endpoint): void {
    ['session' => $session, 'match' => $match, 'game' => $game, 'host' => $host, 'umpire' => $umpire] = liveUmpiredMatch($this);
    $path = $endpoint === 'court' ? "courts/{$session->court_id}/scorer" : "matches/{$match->id}/scorer";
    $this->actingAs($host, 'sanctum')
        ->patchJson("/api/v1/open-play/{$session->id}/{$path}", ['scoring_mode' => 'manual', 'scorer_user_id' => null])
        ->assertOk();

    $this->actingAs($umpire, 'sanctum');

    $this->postJson("/api/v1/matches/{$game->id}/score-events", ['event_uuid' => 'late-point', 'winner' => 0])->assertForbidden();
    $this->postJson("/api/v1/matches/{$game->id}/submit-result", ['winner' => 1, 'score' => '4-11'])->assertForbidden();
    expect((int) $game->fresh()->scorer_id)->toBe($host->id);
})->with(['court assignment' => 'court', 'match assignment' => 'match']);

test('venue staff cannot score or void a match in an outside organizer session', function (): void {
    ['session' => $session, 'game' => $game] = liveUmpiredMatch($this);
    $staff = User::factory()->create(['account_status' => 'active']);
    TenantUser::query()->create([
        'tenant_id' => $session->tenant_id,
        'user_id' => $staff->id,
        'role_id' => Role::query()->firstOrCreate(['name' => 'staff'], ['label' => 'Staff'])->id,
        'status' => 'active',
    ]);

    $this->actingAs($staff, 'sanctum');

    $this->postJson("/api/v1/matches/{$game->id}/score-events", ['event_uuid' => 'staff-point', 'winner' => 0])->assertForbidden();
    $this->postJson("/api/v1/matches/{$game->id}/void", ['reason' => 'Staff voided this match'])->assertForbidden();
});

test('the host can put a waiting match on a chosen court', function (): void {
    ['session' => $session, 'host' => $host] = liveUmpiredMatch($this);
    $court = Court::factory()->create(['tenant_id' => $session->tenant_id]);
    OpenPlayCourtAllocation::factory()->create(['open_play_session_id' => $session->id, 'court_id' => $court->id]);
    $waiting = $session->matches()->create(['team_a' => [], 'team_b' => [], 'status' => 'called']);
    $url = "/api/v1/open-play/{$session->id}/matches/{$waiting->id}/assign-court";

    $this->actingAs($host, 'sanctum')->postJson($url, ['court_id' => $session->court_id])
        ->assertUnprocessable()
        ->assertJsonPath('message', 'That court is busy. Finish its match first, or choose another court.');
    $this->postJson($url, ['court_id' => $court->id])->assertOk();

    expect((int) $waiting->fresh()->court_id)->toBe($court->id);
});

test('a step the session cannot take answers 409 without internal names', function (): void {
    ['session' => $session, 'host' => $host] = liveUmpiredMatch($this);
    $session->update(['status' => 'completed']);

    $response = $this->actingAs($host, 'sanctum')->postJson("/api/v1/open-play/{$session->id}/pause");

    $response->assertConflict();
    expect($response->json('message'))->not->toContain('OpenPlaySession');
});

test('a playoff result sent again does not change the teams of a finished final', function (): void {
    $session = playoffSession(4, 'single_elimination');
    playPlayoffsToTheEnd($session, 0);
    $semifinal = $session->matches()->where('stage', 'playoff')->whereNotNull('winner_next_match_id')->first();
    $final = OpenPlayMatch::query()->findOrFail($semifinal->winner_next_match_id);
    $teams = [$final->team_a, $final->team_b];

    $this->actingAs($session->host, 'sanctum')
        ->postJson("/api/v1/open-play/{$session->id}/matches/{$semifinal->id}/complete", ['team_a_score' => 5, 'team_b_score' => 11])
        ->assertConflict();
    $semifinal->update(['winner_side' => 1]);
    app(PostMatchProcessor::class)->process($semifinal->fresh(), (int) $session->host_id);

    $final->refresh();
    expect([$final->team_a, $final->team_b])->toBe($teams);
});

test('double elimination finishes for every team count', function (int $teams, int $winnerSide): void {
    $session = playoffSession($teams, 'double_elimination');

    playPlayoffsToTheEnd($session, $winnerSide);

    $unfinished = $session->matches()->where('stage', 'playoff')->get()
        ->reject(fn (OpenPlayMatch $match): bool => $match->status->isTerminal());
    expect($unfinished)->toBeEmpty()
        ->and($session->fresh()->competitionStage())->toBe(CompetitionStage::Completed);
})->with([4, 5, 6, 7, 8, 9, 11])->with(['upper seeds win' => 0, 'lower seeds win' => 1]);

test('double elimination plays exactly two games fewer than twice the team count', function (int $teams): void {
    $session = playoffSession($teams, 'double_elimination');

    playPlayoffsToTheEnd($session, 0);

    $played = $session->matches()->where('stage', 'playoff')->where('status', 'completed')->where('is_bye', false)->count();
    expect($played)->toBe(2 * $teams - 2);
})->with([4, 5, 6, 7, 8]);

test('a third-place match with one possible team does not block the bracket', function (): void {
    $session = playoffSession(3, 'single_elimination', ['third_place_match' => true]);

    playPlayoffsToTheEnd($session, 0);

    expect($session->fresh()->competitionStage())->toBe(CompetitionStage::Completed);
});
