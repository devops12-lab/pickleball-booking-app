<?php

use App\Enums\AutomationMode;
use App\Enums\CompetitionStage;
use App\Enums\MatchLifecycleStatus;
use App\Enums\ParticipantState;
use App\Models\Court;
use App\Models\Facility;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Models\OpenPlayTeam;
use App\Models\User;
use App\Services\OpenPlay\PlayoffBracketEngine;
use App\Services\OpenPlay\PlayoffTeamGenerator;
use App\Services\OpenPlay\PostMatchProcessor;
use App\Services\OpenPlay\QualificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function attachExtraCourts(OpenPlaySession $session, int $extraCount): void
{
    $facility = Facility::factory()->create(['tenant_id' => $session->tenant_id]);
    for ($i = 0; $i < $extraCount; $i++) {
        $court = Court::factory()->create(['facility_id' => $facility->id]);
        $session->courts()->attach($court->id);
    }
}

function finishMatchViaProcessor(OpenPlayMatch $match, int $winnerSide, string $score, int $actorId): void
{
    $match->refresh();
    $match->score = $score;
    $match->winner_side = $winnerSide;
    $match->status = MatchLifecycleStatus::Completed->value;
    $match->ended_at = now();
    $match->save();

    app(PostMatchProcessor::class)->process($match->fresh(), $actorId);
}

test('feasibility validator rejects impossible configurations and approves valid ones', function (): void {
    $host = User::factory()->create();
    Sanctum::actingAs($host);

    $this->postJson('/api/v1/open-play/validate-config', [
        'play_mode' => 'doubles',
        'capacity' => 8,
        'court_ids' => [1, 2],
        'min_qualifying_games' => 6,
        'max_qualifying_games' => 4,
        'playoff_config' => [
            'enabled' => true,
            'qualify_count' => 12,
        ],
    ])
        ->assertOk()
        ->assertJsonPath('data.valid', false);

    $this->postJson('/api/v1/open-play/validate-config', [
        'play_mode' => 'doubles',
        'capacity' => 16,
        'court_ids' => [1, 2],
        'min_qualifying_games' => 4,
        'max_qualifying_games' => 4,
        'playoff_config' => [
            'enabled' => true,
            'qualify_count' => 8,
            'format' => 'single_elimination',
            'pairing_strategy' => 'balanced_seed',
        ],
    ])
        ->assertOk()
        ->assertJsonPath('data.valid', true)
        ->assertJsonPath('data.estimates.estimated_qualifying_matches', 16);
});

test('manual mode does not auto-plan, and semi-auto creates recommendations that can be approved or dismissed', function (): void {
    $host = User::factory()->create();
    $session = OpenPlaySession::factory()->ready()->create([
        'host_id' => $host->id,
        'organizer_id' => $host->id,
        'status' => 'ready',
        'play_mode' => 'doubles',
        'automation_mode' => AutomationMode::Manual->value,
    ]);
    attachExtraCourts($session, 1);

    OpenPlayParticipant::factory()->count(8)->checkedIn()->create([
        'open_play_session_id' => $session->id,
    ]);

    Sanctum::actingAs($host);

    // Manual mode starts with 0 auto-planned matches
    $this->postJson("/api/v1/open-play/{$session->id}/start")
        ->assertOk()
        ->assertJsonPath('data.planned_matches', 0);

    expect(OpenPlayMatch::query()->where('open_play_session_id', $session->id)->count())->toBe(0);

    // Switch to Semi-Auto -> generates 2 Proposed recommendations
    $this->patchJson("/api/v1/open-play/{$session->id}/automation", [
        'automation_mode' => 'semi_auto',
    ])->assertOk();

    $recs = $this->getJson("/api/v1/open-play/{$session->id}/recommendations")
        ->assertOk()
        ->json('data');

    expect($recs)->toHaveCount(2);

    // Approve recommendation #1 -> transitions to called
    $this->postJson("/api/v1/open-play/{$session->id}/recommendations/{$recs[0]['id']}/approve")
        ->assertOk()
        ->assertJsonPath('data.status', 'called');

    // Dismiss recommendation #2 -> returns those 4 players to waiting
    $this->postJson("/api/v1/open-play/{$session->id}/recommendations/{$recs[1]['id']}/dismiss")
        ->assertOk();

    expect(OpenPlayMatch::query()->find($recs[1]['id'])->status)->toBe(MatchLifecycleStatus::Cancelled)
        ->and(OpenPlayParticipant::query()
            ->where('open_play_session_id', $session->id)
            ->where('participant_state', ParticipantState::Waiting->value)
            ->count())->toBe(4);
});

test('full 16-player 2-court 4-game qualifying stage transitions to top-8 balanced-seed single elimination playoffs with podium', function (): void {
    $host = User::factory()->create();
    $session = OpenPlaySession::factory()->ready()->create([
        'host_id' => $host->id,
        'organizer_id' => $host->id,
        'status' => 'ready',
        'play_mode' => 'doubles',
        'match_format' => 'fair_queue',
        'automation_mode' => AutomationMode::FullAuto->value,
        'min_qualifying_games' => 4,
        'max_qualifying_games' => 4,
        'playoff_config' => [
            'enabled' => true,
            'auto_generate' => true,
            'qualify_count' => 8,
            'pairing_strategy' => 'balanced_seed',
            'format' => 'single_elimination',
            'third_place_match' => true,
        ],
    ]);
    attachExtraCourts($session, 1); // 2 courts total

    OpenPlayParticipant::factory()->count(16)->checkedIn()->create([
        'open_play_session_id' => $session->id,
    ]);

    Sanctum::actingAs($host);

    $this->postJson("/api/v1/open-play/{$session->id}/start")
        ->assertOk()
        ->assertJsonPath('data.planned_matches', 2);

    // Play out all qualifying matches automatically until stage transitions to Playoffs
    $safety = 0;
    while ($session->fresh()->competitionStage() === CompetitionStage::Qualifying && $safety < 40) {
        $safety++;
        $active = OpenPlayMatch::query()
            ->where('open_play_session_id', $session->id)
            ->where('stage', 'qualifying')
            ->whereNotIn('status', [
                MatchLifecycleStatus::Completed->value,
                MatchLifecycleStatus::Cancelled->value,
                MatchLifecycleStatus::Voided->value,
            ])
            ->get();

        // Invariant: no player may appear in two simultaneous active matches
        $seen = [];
        foreach ($active as $m) {
            foreach ($m->allPlayerIds() as $pid) {
                expect($seen)->not->toContain($pid);
                $seen[] = $pid;
            }
        }

        if ($active->isEmpty()) {
            break;
        }

        foreach ($active as $m) {
            finishMatchViaProcessor($m, ($m->id % 2), '11-7', $host->id);
        }
    }

    $session->refresh();
    $completedQualifying = OpenPlayMatch::query()
        ->where('open_play_session_id', $session->id)
        ->where('stage', 'qualifying')
        ->where('status', MatchLifecycleStatus::Completed->value)
        ->count();

    expect($completedQualifying)->toBe(16)
        ->and($session->competitionStage())->toBe(CompetitionStage::Playoffs);

    // Verify 4 playoff teams created from Top 8 via balanced_seed (1+8, 2+7, 3+6, 4+5)
    $playoffTeams = OpenPlayTeam::query()
        ->where('open_play_session_id', $session->id)
        ->where('is_playoff_team', true)
        ->with('members')
        ->orderBy('seed')
        ->get();

    expect($playoffTeams)->toHaveCount(4);

    $snapshot = $session->qualificationSnapshots()->latest('id')->first();
    expect($snapshot)->not->toBeNull()
        ->and($snapshot->qualified_ids)->toHaveCount(8);

    // Seed #1 must pair Rank 1 and Rank 8
    $seed1MemberIds = $playoffTeams[0]->members->pluck('open_play_participant_id')->map(fn ($v): int => (int) $v)->all();
    expect($seed1MemberIds)->toContain((int) $snapshot->qualified_ids[0])
        ->and($seed1MemberIds)->toContain((int) $snapshot->qualified_ids[7]);

    // Play out Semifinals, Championship, and Third-Place match
    $playoffSafety = 0;
    while ($session->fresh()->competitionStage() === CompetitionStage::Playoffs && $playoffSafety < 15) {
        $playoffSafety++;
        $ready = OpenPlayMatch::query()
            ->where('open_play_session_id', $session->id)
            ->where('stage', 'playoff')
            ->whereNotIn('status', [
                MatchLifecycleStatus::Completed->value,
                MatchLifecycleStatus::Cancelled->value,
                MatchLifecycleStatus::Voided->value,
            ])
            ->get()
            ->filter(fn (OpenPlayMatch $m): bool => ! empty($m->team_a) && ! empty($m->team_b));

        if ($ready->isEmpty()) {
            break;
        }

        foreach ($ready as $pm) {
            finishMatchViaProcessor($pm, 0, '11-5', $host->id);
        }
    }

    $bracket = $this->getJson("/api/v1/open-play/{$session->id}/playoffs/bracket")
        ->assertOk()
        ->json('data');

    expect($session->fresh()->competitionStage())->toBe(CompetitionStage::Completed)
        ->and($bracket['podium']['first'])->not->toBeNull()
        ->and($bracket['podium']['second'])->not->toBeNull()
        ->and($bracket['podium']['third'])->not->toBeNull();
});

test('double elimination triggers grand final reset when lower bracket champion wins grand final 1', function (): void {
    $host = User::factory()->create();
    $session = OpenPlaySession::factory()->inProgress()->create([
        'host_id' => $host->id,
        'organizer_id' => $host->id,
        'play_mode' => 'doubles',
        'playoff_config' => [
            'enabled' => true,
            'qualify_count' => 8,
            'pairing_strategy' => 'ranked',
            'format' => 'double_elimination',
            'grand_final_reset' => true,
        ],
    ]);
    attachExtraCourts($session, 1);

    OpenPlayParticipant::factory()->count(8)->checkedIn()->create([
        'open_play_session_id' => $session->id,
    ]);

    app(QualificationService::class)->freezeStandings($session, $host->id);
    app(PlayoffTeamGenerator::class)->generateTeams($session->fresh(), 'ranked', $host->id);
    app(PlayoffBracketEngine::class)->generateBracket($session->fresh(), $host->id);

    // Complete Upper & Lower rounds until Grand Final is populated
    for ($step = 0; $step < 10; $step++) {
        $ready = OpenPlayMatch::query()
            ->where('open_play_session_id', $session->id)
            ->where('stage', 'playoff')
            ->whereNotIn('bracket_side', ['grand_final', 'grand_final_reset'])
            ->whereNotIn('status', [MatchLifecycleStatus::Completed->value, MatchLifecycleStatus::Cancelled->value])
            ->get()
            ->filter(fn (OpenPlayMatch $m): bool => ! empty($m->team_a) && ! empty($m->team_b));

        if ($ready->isEmpty()) {
            break;
        }

        foreach ($ready as $m) {
            finishMatchViaProcessor($m, 0, '11-8', $host->id);
        }
    }

    $gf = OpenPlayMatch::query()
        ->where('open_play_session_id', $session->id)
        ->where('bracket_side', 'grand_final')
        ->firstOrFail();

    expect($gf->team_a_playoff_id)->not->toBeNull()
        ->and($gf->team_b_playoff_id)->not->toBeNull();

    // Lower Bracket champion (side 1) beats Upper Bracket champion -> triggers Grand Final Reset!
    finishMatchViaProcessor($gf, 1, '9-11', $host->id);

    $reset = OpenPlayMatch::query()
        ->where('open_play_session_id', $session->id)
        ->where('bracket_side', 'grand_final_reset')
        ->firstOrFail();

    expect($session->fresh()->competitionStage())->toBe(CompetitionStage::Playoffs)
        ->and($reset->team_a_playoff_id)->toBe($gf->team_a_playoff_id)
        ->and($reset->team_b_playoff_id)->toBe($gf->team_b_playoff_id);

    // Finish Grand Final Reset -> Championship completes
    finishMatchViaProcessor($reset, 1, '8-11', $host->id);

    $payload = app(PlayoffBracketEngine::class)->bracketPayload($session->fresh());
    expect($session->fresh()->competitionStage())->toBe(CompetitionStage::Completed)
        ->and($payload['podium']['first']['id'])->toBe((string) $gf->team_b_playoff_id);
});

test('multi-scale playoff bracket simulation passes for 4, 8, 12, 16, 24, 32, 48, and 64 players', function (int $playerCount): void {
    $host = User::factory()->create();
    $qualifyCount = min($playerCount, max(4, (int) (floor($playerCount / 2) * 2)));
    $session = OpenPlaySession::factory()->inProgress()->create([
        'host_id' => $host->id,
        'organizer_id' => $host->id,
        'max_participants' => $playerCount,
        'play_mode' => 'doubles',
        'match_format' => 'fifo',
        'playoff_config' => [
            'enabled' => true,
            'qualify_count' => $qualifyCount,
            'pairing_strategy' => 'balanced_seed',
            'format' => 'single_elimination',
        ],
    ]);

    OpenPlayParticipant::factory()->count($playerCount)->checkedIn()->create([
        'open_play_session_id' => $session->id,
    ]);

    app(QualificationService::class)->freezeStandings($session, $host->id);
    $teams = app(PlayoffTeamGenerator::class)->generateTeams($session->fresh(), 'balanced_seed', $host->id);
    app(PlayoffBracketEngine::class)->generateBracket($session->fresh(), $host->id);

    expect($teams->count())->toBe(intdiv($qualifyCount, 2));

    $loops = 0;
    while ($session->fresh()->competitionStage() === CompetitionStage::Playoffs && $loops < 50) {
        $loops++;
        $ready = OpenPlayMatch::query()
            ->where('open_play_session_id', $session->id)
            ->where('stage', 'playoff')
            ->whereNotIn('status', [MatchLifecycleStatus::Completed->value, MatchLifecycleStatus::Cancelled->value])
            ->get()
            ->filter(fn (OpenPlayMatch $m): bool => ! empty($m->team_a) && ! empty($m->team_b));

        if ($ready->isEmpty()) {
            break;
        }

        foreach ($ready as $m) {
            finishMatchViaProcessor($m, 0, '11-6', $host->id);
        }
    }

    expect($session->fresh()->competitionStage())->toBe(CompetitionStage::Completed);
})->with([4, 8, 12, 16, 24, 32, 48, 64]);

test('starting an open play with auto_generate playoffs and all_checked_in immediately generates a bracket with all 8 checked-in players', function (): void {
    $host = User::factory()->create();
    $session = OpenPlaySession::factory()->ready()->create([
        'host_id' => $host->id,
        'organizer_id' => $host->id,
        'status' => 'ready',
        'play_mode' => 'singles',
        'min_qualifying_games' => null,
        'max_qualifying_games' => null,
        'playoff_config' => [
            'enabled' => true,
            'auto_generate' => true,
            'qualify_mode' => 'all_checked_in',
            'qualify_count' => null,
            'format' => 'single_elimination',
            'third_place_match' => true,
        ],
    ]);
    attachExtraCourts($session, 1);

    OpenPlayParticipant::factory()->count(8)->checkedIn()->create([
        'open_play_session_id' => $session->id,
    ]);

    Sanctum::actingAs($host);

    $this->postJson("/api/v1/open-play/{$session->id}/start")
        ->assertOk()
        ->assertJsonPath('data.playoff_bracket_generated', true);

    $bracket = $this->getJson("/api/v1/open-play/{$session->id}/playoffs/bracket")
        ->assertOk()
        ->json('data');

    expect($session->fresh()->competitionStage())->toBe(CompetitionStage::Playoffs)
        ->and($bracket['teams'])->toHaveCount(8)
        ->and($bracket['winners_rounds'])->toHaveCount(3); // Quarterfinals, Semifinals, Championship

    // With 2 courts and 4 Quarterfinal matches, 2 QFs are on court and ONLY the 2 remaining ready QFs appear in Up Next (no empty TBD Semifinals/Final)
    $dashboard = $this->getJson("/api/v1/open-play/{$session->id}/dashboard")
        ->assertOk()
        ->json('data');

    expect($dashboard['up_next'])->toHaveCount(2)
        ->and($dashboard['up_next'][0]['round_name'])->toBe('Quarterfinals')
        ->and($dashboard['up_next'][1]['round_name'])->toBe('Quarterfinals')
        ->and($dashboard['up_next'][0]['team_a'])->not->toBeEmpty()
        ->and($dashboard['up_next'][0]['team_b'])->not->toBeEmpty();
});

test('unauthorized players cannot mutate automation settings or freeze standings', function (): void {
    $host = User::factory()->create();
    $player = User::factory()->create();

    $session = OpenPlaySession::factory()->inProgress()->create([
        'host_id' => $host->id,
        'organizer_id' => $host->id,
    ]);

    Sanctum::actingAs($player);

    $this->patchJson("/api/v1/open-play/{$session->id}/automation", [
        'automation_mode' => 'manual',
    ])->assertForbidden();

    $this->postJson("/api/v1/open-play/{$session->id}/freeze-qualifying")
        ->assertForbidden();

    $this->postJson("/api/v1/open-play/{$session->id}/playoffs/bracket")
        ->assertForbidden();
});
