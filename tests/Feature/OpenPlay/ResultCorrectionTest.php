<?php

use App\Enums\CompetitionStage;
use App\Enums\MatchLifecycleStatus;
use App\Models\AppNotification;
use App\Models\GameMatch;
use App\Models\MatchResultAudit;
use App\Models\MatchResultSubmission;
use App\Models\OpenPlayAutomationLog;
use App\Models\OpenPlayCourtAllocation;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Models\OpenPlayTeam;
use App\Models\PlayerStatistic;
use App\Models\Role;
use App\Models\TenantUser;
use App\Models\User;
use App\Services\OpenPlay\PlayoffBracketEngine;
use App\Services\OpenPlay\PlayoffTeamGenerator;
use App\Services\OpenPlay\QualificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * A singles match the host recorded as 11-5 for the first player.
 *
 * @return array{session: OpenPlaySession, match: OpenPlayMatch, host: User, umpire: User, winner: User, loser: User, url: string}
 */
function recordedMatch(object $test): array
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
    $url = "/api/v1/open-play/{$session->id}/matches/{$match->id}";
    $test->actingAs($host, 'sanctum')->postJson("{$url}/start")->assertOk();
    $test->postJson("{$url}/complete", ['team_a_score' => 11, 'team_b_score' => 5])->assertOk();

    return [
        'session' => $session,
        'match' => $match->fresh(),
        'host' => $host,
        'umpire' => $umpire,
        'winner' => $first->user,
        'loser' => $second->user,
        'url' => $url,
    ];
}

/**
 * @param  array<string, mixed>  $config
 */
function playoffsFor(int $teams, string $format, array $config = []): OpenPlaySession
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

function playoffUrl(OpenPlayMatch $match, string $action): string
{
    return "/api/v1/open-play/{$match->open_play_session_id}/matches/{$match->id}/{$action}";
}

/**
 * Record a win for one side in every playoff match that has both teams.
 */
function finishPlayoffs(object $test, OpenPlaySession $session, int $winnerSide = 0): void
{
    for ($round = 0; $round < 40; $round++) {
        $ready = $session->matches()->where('stage', 'playoff')->get()->first(
            fn (OpenPlayMatch $match): bool => ! $match->status->isTerminal()
                && ! empty($match->team_a) && ! empty($match->team_b),
        );

        if ($ready === null) {
            return;
        }

        $test->postJson(playoffUrl($ready, 'complete'), [
            'team_a_score' => $winnerSide === 0 ? 11 : 5,
            'team_b_score' => $winnerSide === 0 ? 5 : 11,
        ])->assertOk();
    }
}

test('the host corrects a score and keeps the same winner', function (): void {
    ['match' => $match, 'host' => $host, 'url' => $url] = recordedMatch($this);

    $response = $this->postJson("{$url}/corrections", ['team_a_score' => 11, 'team_b_score' => 7, 'reason' => 'Typed the wrong score']);

    $response->assertOk()->assertJsonPath('data.changed', true);
    expect($match->fresh())->score->toBe('11-7')->winner_side->toBe(0)
        ->and(GameMatch::query()->find($match->match_id)->score)->toBe('11-7')
        ->and(MatchResultAudit::query()->where('action', 'score_corrected')->sole())
        ->actor_id->toBe($host->id)
        ->notes->toBe('Typed the wrong score')
        ->previous_state->toBe(['score' => '11-5', 'winner_side' => 0])
        ->new_state->toBe(['score' => '11-7', 'winner_side' => 0]);
});

test('correcting the winner moves the player totals and tells both players', function (): void {
    ['match' => $match, 'winner' => $winner, 'loser' => $loser, 'url' => $url] = recordedMatch($this);

    $this->postJson("{$url}/corrections", ['team_a_score' => 5, 'team_b_score' => 11])->assertOk();

    expect($match->fresh())->score->toBe('5-11')->winner_side->toBe(1)
        ->and(PlayerStatistic::query()->where('user_id', $winner->id)->sole())->matches_played->toBe(1)->matches_won->toBe(0)->matches_lost->toBe(1)
        ->and(PlayerStatistic::query()->where('user_id', $loser->id)->sole())->matches_played->toBe(1)->matches_won->toBe(1)->matches_lost->toBe(0)
        ->and(AppNotification::query()->where('type', 'result_corrected')->pluck('user_id')->all())
        ->toEqualCanonicalizing([$winner->id, $loser->id]);
});

test('saving the same result again changes nothing', function (): void {
    ['match' => $match, 'url' => $url] = recordedMatch($this);

    $this->postJson("{$url}/corrections", ['team_a_score' => 11, 'team_b_score' => 5])
        ->assertOk()
        ->assertJsonPath('data.changed', false)
        ->assertJsonPath('data.errors', []);

    expect(MatchResultAudit::query()->where('action', 'score_corrected')->exists())->toBeFalse()
        ->and($match->fresh()->version)->toBe($match->version);
});

test('a corrected result must make sense', function (array $result, string $field): void {
    ['match' => $match, 'url' => $url] = recordedMatch($this);

    $this->postJson("{$url}/corrections", $result)->assertUnprocessable()->assertJsonValidationErrors($field);

    expect($match->fresh()->score)->toBe('11-5');
})->with([
    'tied score' => [['team_a_score' => 9, 'team_b_score' => 9], 'team_b_score'],
    'one score missing' => [['team_a_score' => 9], 'team_b_score'],
    'winner lost the games' => [['winner_side' => 0, 'score' => '11-5, 7-11, 4-11'], 'winner_side'],
]);

test('only the host can correct or review a result', function (string $endpoint): void {
    ['match' => $match, 'session' => $session, 'winner' => $winner, 'url' => $url] = recordedMatch($this);
    $submission = MatchResultSubmission::factory()->create(['open_play_match_id' => $match->id]);
    $staff = User::factory()->create(['account_status' => 'active']);
    TenantUser::query()->create([
        'tenant_id' => $session->tenant_id,
        'user_id' => $staff->id,
        'role_id' => Role::query()->firstOrCreate(['name' => 'staff'], ['label' => 'Staff'])->id,
        'status' => 'active',
    ]);
    $path = $url.str_replace('{submission}', (string) $submission->id, $endpoint);
    $body = ['team_a_score' => 5, 'team_b_score' => 11, 'decision' => 'approve'];

    $this->actingAs($winner, 'sanctum')->postJson($path, $body)->assertForbidden();
    $this->actingAs($staff, 'sanctum')->postJson($path, $body)->assertForbidden();

    expect($match->fresh()->score)->toBe('11-5')
        ->and($submission->fresh()->status)->toBe('pending');
})->with(['/corrections', '/submissions/{submission}/review']);

test('a match without a final result cannot be corrected', function (string $status): void {
    ['match' => $match, 'url' => $url] = recordedMatch($this);
    $match->forceFill(['status' => $status])->save();

    $this->postJson("{$url}/corrections", ['team_a_score' => 5, 'team_b_score' => 11])
        ->assertConflict()
        ->assertJsonPath('message', "This match doesn't have a final result yet.");
})->with(['in_progress', 'voided']);

test('a qualifying result is locked once the playoffs use the standings', function (): void {
    ['session' => $session, 'match' => $match, 'host' => $host, 'url' => $url] = recordedMatch($this);
    app(QualificationService::class)->freezeStandings($session->fresh(), $host->id);

    $this->postJson("{$url}/corrections", ['team_a_score' => 5, 'team_b_score' => 11])
        ->assertConflict()
        ->assertJsonPath('message', "The playoffs already use these standings, so this result can't be changed.");

    expect($match->fresh()->winner_side)->toBe(0);
});

test('a player report waits for the host and shows on the dashboard', function (): void {
    ['session' => $session, 'match' => $match, 'host' => $host, 'loser' => $loser, 'url' => $url] = recordedMatch($this);

    $this->actingAs($loser, 'sanctum')
        ->postJson("{$url}/correction-requests", ['team_a_score' => 9, 'team_b_score' => 11])
        ->assertCreated();

    expect($match->fresh()->score)->toBe('11-5');
    $this->actingAs($host, 'sanctum')
        ->getJson("/api/v1/open-play/{$session->id}/dashboard")
        ->assertOk()
        ->assertJsonCount(1, 'data.result_reviews')
        ->assertJsonPath('data.result_reviews.0.submitted_by', $loser->name)
        ->assertJsonPath('data.result_reviews.0.submitted_score', '9-11')
        ->assertJsonPath('data.result_reviews.0.recorded_score', '11-5')
        ->assertJsonPath('data.recent_matches.0.under_review', true);
});

test('only people from the match can report its result', function (): void {
    ['session' => $session, 'umpire' => $umpire, 'url' => $url] = recordedMatch($this);
    $bystander = OpenPlayParticipant::factory()->checkedIn()->create(['open_play_session_id' => $session->id])->user;
    $body = ['team_a_score' => 9, 'team_b_score' => 11];

    $this->actingAs($bystander, 'sanctum')->postJson("{$url}/correction-requests", $body)->assertForbidden();
    $this->actingAs($umpire, 'sanctum')->postJson("{$url}/correction-requests", $body)->assertCreated();

    expect(MatchResultSubmission::query()->sole()->submitted_by)->toBe($umpire->id);
});

test('reporting the recorded score again is refused', function (): void {
    ['loser' => $loser, 'url' => $url] = recordedMatch($this);

    $this->actingAs($loser, 'sanctum')
        ->postJson("{$url}/correction-requests", ['team_a_score' => 11, 'team_b_score' => 5])
        ->assertConflict();

    expect(MatchResultSubmission::query()->exists())->toBeFalse();
});

test('approving a report changes the result once and tells the sender', function (): void {
    ['match' => $match, 'host' => $host, 'loser' => $loser, 'url' => $url] = recordedMatch($this);
    $submission = MatchResultSubmission::factory()->create([
        'open_play_match_id' => $match->id,
        'submitted_by' => $loser->id,
        'score' => '9-11',
    ]);
    $path = "{$url}/submissions/{$submission->id}/review";

    $this->postJson($path, ['decision' => 'approve'])->assertOk();
    $this->postJson($path, ['decision' => 'reject'])->assertConflict();

    expect($match->fresh())->score->toBe('9-11')->winner_side->toBe(1)
        ->and($submission->fresh())->status->toBe('approved')->reviewed_by->toBe($host->id)
        ->and(AppNotification::query()->where('type', 'result_reviewed')->sole()->user_id)->toBe($loser->id);
});

test('turning a report down keeps the result', function (): void {
    ['match' => $match, 'url' => $url] = recordedMatch($this);
    $submission = MatchResultSubmission::factory()->create(['open_play_match_id' => $match->id]);

    $this->postJson("{$url}/submissions/{$submission->id}/review", ['decision' => 'reject'])->assertOk();

    expect($match->fresh()->score)->toBe('11-5')
        ->and($submission->fresh()->status)->toBe('rejected');
});

test('a report that can no longer be applied stays waiting', function (): void {
    ['session' => $session, 'match' => $match, 'host' => $host, 'url' => $url] = recordedMatch($this);
    $submission = MatchResultSubmission::factory()->create(['open_play_match_id' => $match->id]);
    app(QualificationService::class)->freezeStandings($session->fresh(), $host->id);

    $this->postJson("{$url}/submissions/{$submission->id}/review", ['decision' => 'approve'])->assertConflict();

    expect($submission->fresh()->status)->toBe('pending')
        ->and($match->fresh()->score)->toBe('11-5');
});

test('a report from another match cannot be reviewed here', function (): void {
    ['url' => $url] = recordedMatch($this);
    $other = MatchResultSubmission::factory()->create();

    $this->postJson("{$url}/submissions/{$other->id}/review", ['decision' => 'approve'])->assertNotFound();

    expect($other->fresh()->status)->toBe('pending');
});

test('a player sees where to report a result and the host does not', function (): void {
    ['session' => $session, 'match' => $match, 'host' => $host, 'loser' => $loser] = recordedMatch($this);

    $this->actingAs($loser, 'sanctum')->getJson("/api/v1/matches/{$match->match_id}")
        ->assertOk()
        ->assertJsonPath('data.report', ['session_id' => (string) $session->id, 'match_id' => (string) $match->id, 'pending' => false]);
    $this->actingAs($host, 'sanctum')->getJson("/api/v1/matches/{$match->match_id}")
        ->assertOk()
        ->assertJsonPath('data.report', null);
});

test('correcting a semifinal winner sends the other team to the final', function (): void {
    $session = playoffsFor(4, 'single_elimination', ['third_place_match' => true]);
    $semifinal = $session->matches()->where('stage', 'playoff')->where('round_number', 1)->where('bracket_side', 'winners')->orderBy('slot_index')->first();
    $this->actingAs($session->host, 'sanctum')
        ->postJson(playoffUrl($semifinal, 'complete'), ['team_a_score' => 11, 'team_b_score' => 5])->assertOk();

    $this->postJson(playoffUrl($semifinal, 'corrections'), ['team_a_score' => 5, 'team_b_score' => 11])->assertOk();

    $semifinal->refresh();
    $side = $semifinal->winner_next_side === 0 ? 'team_a' : 'team_b';
    $final = OpenPlayMatch::query()->find($semifinal->winner_next_match_id);
    expect($final->{"{$side}_playoff_id"})->toBe($semifinal->team_b_playoff_id)
        ->and($final->{$side})->toBe($semifinal->team_b);
});

test('a playoff winner cannot change after the next match is played, but the score can', function (): void {
    $session = playoffsFor(4, 'single_elimination');
    $this->actingAs($session->host, 'sanctum');
    finishPlayoffs($this, $session);
    $semifinal = $session->matches()->where('stage', 'playoff')->where('round_number', 1)->first();
    $final = OpenPlayMatch::query()->find($semifinal->winner_next_match_id);

    $this->postJson(playoffUrl($semifinal, 'corrections'), ['team_a_score' => 5, 'team_b_score' => 11])->assertConflict();
    $this->postJson(playoffUrl($semifinal, 'corrections'), ['team_a_score' => 11, 'team_b_score' => 9])->assertOk();

    expect($semifinal->fresh())->score->toBe('11-9')->winner_side->toBe(0)
        ->and($final->fresh()->only(['team_a', 'team_b', 'score']))->toBe($final->only(['team_a', 'team_b', 'score']));
});

test('correcting the final swaps the champion', function (): void {
    $session = playoffsFor(4, 'single_elimination');
    $this->actingAs($session->host, 'sanctum');
    finishPlayoffs($this, $session);
    $final = $session->matches()->where('stage', 'playoff')->whereNull('winner_next_match_id')->sole();

    $this->postJson(playoffUrl($final, 'corrections'), ['team_a_score' => 5, 'team_b_score' => 11])->assertOk();

    expect(OpenPlayTeam::query()->find($final->team_a_playoff_id)->eliminated_at)->not->toBeNull()
        ->and(OpenPlayTeam::query()->find($final->team_b_playoff_id)->eliminated_at)->toBeNull()
        ->and($session->fresh()->competitionStage())->toBe(CompetitionStage::Completed);
    $this->getJson("/api/v1/open-play/{$session->id}/playoffs/bracket")
        ->assertJsonPath('data.podium.first.id', (string) $final->team_b_playoff_id);
});

test('correcting a grand final reopens the deciding match', function (): void {
    $session = playoffsFor(4, 'double_elimination', ['grand_final_reset' => true]);
    $this->actingAs($session->host, 'sanctum');
    finishPlayoffs($this, $session);
    $grandFinal = $session->matches()->where('bracket_side', 'grand_final')->sole();

    $this->postJson(playoffUrl($grandFinal, 'corrections'), ['team_a_score' => 5, 'team_b_score' => 11])->assertOk();

    $reset = $session->matches()->where('bracket_side', 'grand_final_reset')->sole();
    expect($reset->status->isPreStart())->toBeTrue()
        ->and($reset->team_a_playoff_id)->toBe($grandFinal->team_a_playoff_id)
        ->and($reset->team_b_playoff_id)->toBe($grandFinal->team_b_playoff_id)
        ->and($session->fresh()->competitionStage())->toBe(CompetitionStage::Playoffs);
});

test('a grand final cannot need another match after the session ended', function (): void {
    $session = playoffsFor(4, 'double_elimination', ['grand_final_reset' => true]);
    $this->actingAs($session->host, 'sanctum');
    finishPlayoffs($this, $session);
    $this->postJson("/api/v1/open-play/{$session->id}/complete")->assertOk();
    $grandFinal = $session->matches()->where('bracket_side', 'grand_final')->sole();

    $this->postJson(playoffUrl($grandFinal, 'corrections'), ['team_a_score' => 5, 'team_b_score' => 11])->assertConflict();

    expect($grandFinal->fresh()->winner_side)->toBe(0)
        ->and($session->fresh()->competitionStage())->toBe(CompetitionStage::Completed);
});

test('every first round correction still lets the bracket finish', function (int $teams): void {
    $session = playoffsFor($teams, 'double_elimination', ['grand_final_reset' => true]);
    $this->actingAs($session->host, 'sanctum');
    $first = $session->matches()->where('stage', 'playoff')->where('bracket_side', 'winners')->where('round_number', 1)
        ->where('is_bye', false)->get();

    foreach ($first as $match) {
        $this->postJson(playoffUrl($match, 'complete'), ['team_a_score' => 11, 'team_b_score' => 5])->assertOk();
        $this->postJson(playoffUrl($match, 'corrections'), ['team_a_score' => 5, 'team_b_score' => 11])->assertOk();
    }
    finishPlayoffs($this, $session);

    expect($session->fresh()->competitionStage())->toBe(CompetitionStage::Completed)
        ->and($session->matches()->where('stage', 'playoff')->get()->every(fn (OpenPlayMatch $match): bool => $match->status->isTerminal()))->toBeTrue();
})->with([4, 5, 6, 7]);

test('a playoff match cannot be cancelled', function (): void {
    $session = playoffsFor(4, 'single_elimination');
    $match = $session->matches()->where('stage', 'playoff')->where('round_number', 1)->first();

    $this->actingAs($session->host, 'sanctum')
        ->postJson(playoffUrl($match, 'cancel'))
        ->assertConflict()
        ->assertJsonPath('message', 'A playoff match needs a winner so the bracket can continue. Choose which team goes through instead.');

    expect($match->fresh()->status)->toBe($match->status);
});

test('a walkover sends the chosen team through without counting a game', function (): void {
    $session = playoffsFor(4, 'single_elimination');
    $match = $session->matches()->where('stage', 'playoff')->where('round_number', 1)->first();
    $this->actingAs($session->host, 'sanctum');
    $this->postJson(playoffUrl($match, 'start'))->assertOk();

    $this->postJson(playoffUrl($match, 'complete'), ['walkover' => true, 'winner_side' => 1])->assertOk();

    $match->refresh();
    $side = $match->winner_next_side === 0 ? 'team_a_playoff_id' : 'team_b_playoff_id';
    expect($match)->status->toBe(MatchLifecycleStatus::Completed)->score->toBe('W/O')->winner_side->toBe(1)
        ->and(OpenPlayMatch::query()->find($match->winner_next_match_id)->{$side})->toBe($match->team_b_playoff_id)
        ->and(GameMatch::query()->find($match->match_id)->status)->toBe('voided')
        ->and((int) PlayerStatistic::query()->sum('matches_played'))->toBe(0);
});

test('a playoff match without both teams cannot get a result', function (): void {
    $session = playoffsFor(4, 'single_elimination');
    $final = $session->matches()->where('stage', 'playoff')->whereNull('winner_next_match_id')->sole();

    $this->actingAs($session->host, 'sanctum')
        ->postJson(playoffUrl($final, 'complete'), ['walkover' => true, 'winner_side' => 0])
        ->assertConflict();

    expect($final->fresh()->winner_side)->toBeNull();
});

test('the final decides the champion when the third place match finishes last', function (): void {
    $session = playoffsFor(4, 'single_elimination', ['third_place_match' => true]);
    $this->actingAs($session->host, 'sanctum');
    $matches = $session->matches()->where('stage', 'playoff')->get();
    $order = $matches->where('round_number', 1)
        ->concat($matches->where('bracket_side', 'winners')->whereNull('winner_next_match_id'))
        ->concat($matches->where('bracket_side', 'third_place'))
        ->unique('id');

    foreach ($order as $match) {
        $this->postJson(playoffUrl($match, 'complete'), ['team_a_score' => 11, 'team_b_score' => 5])->assertOk();
    }

    $final = $session->matches()->where('bracket_side', 'winners')->whereNull('winner_next_match_id')->where('stage', 'playoff')->sole();
    expect(OpenPlayAutomationLog::query()->where('action', 'championship_completed')->sole()->payload['champion_team_id'])
        ->toBe($final->team_a_playoff_id);
});

test('a bracket that fails to move on is explained in plain words and can be retried', function (): void {
    $session = playoffsFor(4, 'single_elimination');
    $match = $session->matches()->where('stage', 'playoff')->where('round_number', 1)->first();
    $this->actingAs($session->host, 'sanctum');
    OpenPlayMatch::updating(function (OpenPlayMatch $saved) use ($match): void {
        if ((int) $saved->id === (int) $match->winner_next_match_id) {
            throw new RuntimeException('SQLSTATE[HY000]: secret detail');
        }
    });

    $response = $this->postJson(playoffUrl($match, 'complete'), ['team_a_score' => 11, 'team_b_score' => 5])->assertOk();
    OpenPlayMatch::flushEventListeners();
    $this->postJson(playoffUrl($match, 'corrections'), ['team_a_score' => 11, 'team_b_score' => 5])->assertOk();

    expect($response->json('data.errors'))->toBe(["The result is saved, but the bracket didn't move on. Open the match under Recent Matches and save the same result again."]);
    $side = $match->winner_next_side === 0 ? 'team_a_playoff_id' : 'team_b_playoff_id';
    expect(OpenPlayMatch::query()->find($match->winner_next_match_id)->{$side})->toBe($match->fresh()->team_a_playoff_id);
});

test('the bracket result endpoint finishes a match like the live console does', function (): void {
    $session = playoffsFor(4, 'single_elimination');
    $match = $session->matches()->where('stage', 'playoff')->where('round_number', 1)->first();

    $this->actingAs($session->host, 'sanctum')
        ->postJson(playoffUrl($match, 'result'), ['winner_side' => 0, 'score' => '11-5'])
        ->assertOk();

    $match->refresh();
    $side = $match->winner_next_side === 0 ? 'team_a_playoff_id' : 'team_b_playoff_id';
    expect($match->processed_at)->not->toBeNull()
        ->and(OpenPlayCourtAllocation::query()->where('current_match_id', $match->id)->exists())->toBeFalse()
        ->and(OpenPlayMatch::query()->find($match->winner_next_match_id)->{$side})->toBe($match->team_a_playoff_id);
});
