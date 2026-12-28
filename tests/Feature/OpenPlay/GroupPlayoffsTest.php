<?php

use App\Enums\CourtAllocationStatus;
use App\Enums\MatchLifecycleStatus;
use App\Models\AppNotification;
use App\Models\AuditLog;
use App\Models\Court;
use App\Models\OpenPlayGroup;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Models\OpenPlayTeam;
use App\Models\PlayerProfile;
use App\Models\User;
use App\Services\OpenPlay\AutoPlanner;
use App\Services\OpenPlay\GroupStandings;
use App\Services\OpenPlay\MatchLifecycleManager;
use App\Services\OpenPlay\PostMatchProcessor;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->host = levelledUser('intermediate');
    $this->session = OpenPlaySession::factory()->inProgress()->create([
        'host_id' => $this->host->id,
        'organizer_type' => 'personal',
        'organizer_id' => $this->host->id,
        'play_mode' => 'doubles',
        'match_format' => 'fair_queue',
        'automation_mode' => 'full_auto',
        'max_participants' => 60,
    ]);
    $this->courts = Court::factory()->count(3)->create(['tenant_id' => $this->session->tenant_id]);
    $this->session->update(['court_id' => $this->courts[0]->id]);
    $this->session->courts()->sync($this->courts->modelKeys());
    $this->actingAs($this->host, 'sanctum');
});

function levelledUser(string $level): User
{
    $user = User::factory()->create();
    PlayerProfile::query()->updateOrCreate(['user_id' => $user->id], ['display_name' => $user->name, 'skill_level' => $level]);

    return $user;
}

/** @return list<OpenPlayParticipant> */
function levelledPlayers(int $count, string $level): array
{
    return array_map(fn (): OpenPlayParticipant => OpenPlayParticipant::factory()->waiting()->create([
        'open_play_session_id' => test()->session->id,
        'user_id' => levelledUser($level)->id,
    ]), range(1, $count));
}

function groupSessionUrl(string $path): string
{
    return '/api/v1/open-play/'.test()->session->id.'/'.$path;
}

function bracketSettings(array $settings = []): array
{
    return ['playoff_config' => $settings + [
        'enabled' => true, 'name' => 'Beginner Championship', 'qualify_count' => 4,
        'format' => 'single_elimination', 'pairing_strategy' => 'balanced_seed',
    ]];
}

/** Beginner on court 1, Advanced on courts 2 and 3. */
function saveTwoGroups(array $beginner = [], array $advanced = [], array $settings = [])
{
    return test()->putJson(groupSessionUrl('groups'), $settings + [
        'assignment' => 'automatic',
        'groups' => [
            $beginner + ['name' => 'Beginner', 'levels' => ['beginner', 'novice'], 'court_ids' => [test()->courts[0]->id]],
            $advanced + ['name' => 'Advanced', 'levels' => ['advanced', 'pro'], 'court_ids' => [test()->courts[1]->id, test()->courts[2]->id]],
        ],
    ]);
}

function playGroup(string $name): OpenPlayGroup
{
    return OpenPlayGroup::query()->where('open_play_session_id', test()->session->id)->where('name', $name)->sole();
}

function pauseAutomation(): void
{
    test()->session->update(['automation_mode' => 'manual']);
}

/** A finished game of one group. */
function groupResult(?OpenPlayGroup $group, array $teamA, array $teamB, string $score): OpenPlayMatch
{
    [$a, $b] = array_map('intval', explode('-', $score));

    return OpenPlayMatch::query()->create([
        'open_play_session_id' => test()->session->id,
        'open_play_group_id' => $group?->id,
        'team_a' => array_map(fn (OpenPlayParticipant $p): int => $p->id, $teamA),
        'team_b' => array_map(fn (OpenPlayParticipant $p): int => $p->id, $teamB),
        'stage' => 'qualifying',
        'status' => MatchLifecycleStatus::Completed,
        'score' => $score,
        'winner_side' => $a > $b ? 0 : 1,
        'processed_at' => now(),
    ]);
}

/** Record a result the way the host does. */
function finishPlayoffMatch(OpenPlayMatch $match, int $winner = 0): void
{
    app(MatchLifecycleManager::class)->submitQuickResult($match, $winner === 0 ? '11-5' : '5-11', $winner, test()->host->id);
    app(PostMatchProcessor::class)->process($match->fresh(), test()->host->id);
}

/** @return list<int> */
function rankedIds(OpenPlayGroup $group): array
{
    return array_map(
        fn (array $row): int => (int) $row['participant_id'],
        app(GroupStandings::class)->players(test()->session->fresh(), $group->fresh()),
    );
}

test('each group ranks its own players from its own finished matches', function (): void {
    pauseAutomation();
    [$a, $b, $c, $d] = levelledPlayers(4, 'beginner');
    [$e, $f, $g, $h] = levelledPlayers(4, 'advanced');
    saveTwoGroups()->assertOk();
    groupResult(playGroup('Beginner'), [$a, $b], [$c, $d], '11-4');
    groupResult(playGroup('Beginner'), [$a, $c], [$b, $d], '11-9');
    groupResult(playGroup('Advanced'), [$g, $h], [$e, $f], '11-2');
    // Neither an unfinished match nor a mixed one counts for a group.
    OpenPlayMatch::query()->create([
        'open_play_session_id' => $this->session->id, 'open_play_group_id' => playGroup('Beginner')->id,
        'team_a' => [$d->id, $c->id], 'team_b' => [$a->id, $b->id], 'status' => MatchLifecycleStatus::InProgress, 'score' => '9-0',
    ]);
    groupResult(null, [$d, $e], [$a, $f], '11-0');

    $boards = $this->getJson(groupSessionUrl('leaderboard'))->assertOk()->json('data.groups');

    expect($boards)->toHaveCount(2)
        ->and($boards[0]['name'])->toBe('Beginner')
        ->and(array_column($boards[0]['players'], 'participant_id'))->toBe(array_map('strval', [$a->id, $b->id, $c->id, $d->id]))
        ->and($boards[0]['players'][0])->toMatchArray(['rank' => 1, 'games' => 2, 'wins' => 2, 'points_for' => 22, 'points_against' => 13, 'point_diff' => 9, 'win_pct' => 100])
        ->and($boards[0]['players'][0])->not->toHaveKey('ids')
        ->and(array_column($boards[1]['players'], 'rank'))->toBe([1, 2, 3, 4])
        ->and($boards[1]['players'][0]['participant_id'])->toBe((string) $g->id);

    // The session list still counts everything and says where each one is in their group.
    $row = collect($this->getJson(groupSessionUrl('standings'))->json('data'))->firstWhere('participant_id', (string) $a->id);
    expect($row)->toMatchArray(['games' => 3, 'wins' => 2, 'group_id' => (string) playGroup('Beginner')->id, 'group_rank' => 1]);
});

test('win rate comes before wins, and a level pair is settled by the match between them', function (): void {
    pauseAutomation();
    $this->session->update(['play_mode' => 'singles']);
    [$a, $b, $c, $d] = levelledPlayers(4, 'beginner');
    saveTwoGroups()->assertOk();
    $group = playGroup('Beginner');
    // d: one win of one. b and a: one win, one loss, 20 scored and 20 conceded each.
    groupResult($group, [$d], [$c], '11-1');
    groupResult($group, [$b], [$a], '11-9');
    groupResult($group, [$a], [$c], '11-9');
    groupResult($group, [$c], [$b], '11-9');

    expect(rankedIds($group))->toBe([$d->id, $b->id, $a->id, $c->id]);
});

test('a host can put point difference first in one group', function (): void {
    pauseAutomation();
    $this->session->update(['play_mode' => 'singles']);
    [$a, $b, $c, $d] = levelledPlayers(4, 'beginner');
    saveTwoGroups(['playoff_config' => ['tiebreakers' => ['point_diff', 'wins']]])->assertOk();
    $group = playGroup('Beginner');
    groupResult($group, [$a], [$b], '11-9');
    groupResult($group, [$a], [$c], '11-9');
    groupResult($group, [$d], [$c], '11-0');
    groupResult($group, [$b], [$d], '11-9');

    expect(rankedIds($group)[0])->toBe($d->id);
});

test('results stay with the group they were played in when a player moves', function (): void {
    pauseAutomation();
    [$a, $b, $c, $d] = levelledPlayers(4, 'beginner');
    levelledPlayers(4, 'advanced');
    saveTwoGroups()->assertOk();
    groupResult(playGroup('Beginner'), [$a, $b], [$c, $d], '11-4');

    $this->putJson(groupSessionUrl("participants/{$a->id}/group"), ['group_id' => playGroup('Advanced')->id, 'reason' => 'Too strong'])->assertOk();

    [$beginner, $advanced] = $this->getJson(groupSessionUrl('leaderboard'))->json('data.groups');
    expect(collect($beginner['players'])->firstWhere('participant_id', (string) $a->id))->toMatchArray(['wins' => 1, 'has_moved' => true])
        ->and(collect($advanced['players'])->firstWhere('participant_id', (string) $a->id))->toMatchArray(['wins' => 0, 'has_moved' => false])
        ->and(AppNotification::query()->where('user_id', $a->user_id)->where('type', 'open_play_group_changed')->sole()->body)
        ->toContain('Advanced')->toContain($this->courts[1]->name);
});

test('fixed partners rank as a team and reach the playoffs together', function (): void {
    pauseAutomation();
    $this->session->update(['team_mode' => 'fixed_partners']);
    $players = levelledPlayers(8, 'beginner');
    saveTwoGroups(bracketSettings(['pairing_strategy' => null]))->assertOk();
    $group = playGroup('Beginner');

    foreach (array_chunk($players, 2) as $index => $pair) {
        $team = OpenPlayTeam::query()->create(['open_play_session_id' => $this->session->id, 'name' => 'Pair '.($index + 1)]);
        array_walk($pair, fn (OpenPlayParticipant $p) => $team->members()->create(['open_play_participant_id' => $p->id]));
    }

    [$one, $two, $three, $four] = array_chunk($players, 2);
    groupResult($group, $three, $one, '11-3');
    groupResult($group, $four, $two, '11-8');

    $teams = $this->getJson(groupSessionUrl('leaderboard'))->json('data.groups.0.teams');
    expect(array_column($teams, 'name'))->toBe(['Pair 3', 'Pair 4', 'Pair 2', 'Pair 1'])
        ->and(array_column($teams, 'qualified'))->toBe([true, true, false, false]);

    $this->postJson(groupSessionUrl('playoffs/bracket'), ['group_id' => $group->id])->assertCreated()->assertJsonCount(2, 'data.teams');
    $final = OpenPlayMatch::query()->where('stage', 'playoff')->sole();
    expect([$final->team_a, $final->team_b])->toEqualCanonicalizing([
        [$three[0]->id, $three[1]->id], [$four[0]->id, $four[1]->id],
    ]);
});

test('one group plays its bracket to a champion while the other keeps playing', function (): void {
    pauseAutomation();
    $beginners = levelledPlayers(8, 'beginner');
    levelledPlayers(9, 'advanced');
    saveTwoGroups(bracketSettings(['qualify_count' => 8, 'third_place_match' => true]))->assertOk();
    $group = playGroup('Beginner');
    groupResult($group, [$beginners[0], $beginners[1]], [$beginners[2], $beginners[3]], '11-4');
    $this->session->update(['automation_mode' => 'full_auto']);

    $this->postJson(groupSessionUrl('freeze-qualifying'), ['group_id' => $group->id])->assertCreated();
    $this->postJson(groupSessionUrl('playoffs/bracket'), ['group_id' => $group->id])
        ->assertCreated()
        ->assertJsonPath('data.name', 'Beginner Championship')
        ->assertJsonPath('data.competition_stage', 'playoffs')
        ->assertJsonCount(4, 'data.teams');
    app(AutoPlanner::class)->plan($this->session->fresh());

    // The bracket stays on the group's own court, and the other group fills both of its courts.
    $playoff = fn () => OpenPlayMatch::query()->where('stage', 'playoff')->where('status', MatchLifecycleStatus::Called)->orderBy('id');
    expect($this->session->fresh()->competitionStage()->value)->toBe('qualifying')
        ->and($playoff()->pluck('court_id')->all())->toBe([$this->courts[0]->id])
        ->and(OpenPlayMatch::query()->where('open_play_group_id', playGroup('Advanced')->id)->pluck('court_id')->sort()->values()->all())
        ->toBe([$this->courts[1]->id, $this->courts[2]->id]);

    for ($played = 0; $played < 4; $played++) {
        finishPlayoffMatch($playoff()->firstOrFail());
    }

    expect($group->fresh()->competitionStage()->value)->toBe('completed')
        ->and(playGroup('Advanced')->competitionStage()->value)->toBe('qualifying')
        ->and($this->session->fresh()->competitionStage()->value)->toBe('qualifying');
    $this->getJson(groupSessionUrl('playoffs/bracket?group_id='.$group->id))
        ->assertOk()
        ->assertJsonPath('data.podium.first.seed', 1)
        ->assertJsonPath('data.podium.third.id', fn ($id): bool => $id !== null);
});

test('two groups hold separate brackets with their own teams', function (): void {
    pauseAutomation();
    levelledPlayers(4, 'beginner');
    levelledPlayers(8, 'advanced');
    saveTwoGroups(bracketSettings(), bracketSettings(['name' => 'Advanced Cup', 'qualify_count' => 8, 'format' => 'double_elimination']))->assertOk();
    [$beginner, $advanced] = [playGroup('Beginner'), playGroup('Advanced')];

    $this->postJson(groupSessionUrl('playoffs/bracket'), ['group_id' => $beginner->id])->assertCreated();
    $this->postJson(groupSessionUrl('playoffs/bracket'), ['group_id' => $advanced->id])->assertCreated()->assertJsonPath('data.format', 'double_elimination');
    $this->postJson(groupSessionUrl('playoffs/bracket'), ['group_id' => $beginner->id])->assertUnprocessable();

    expect(OpenPlayTeam::query()->where('is_playoff_team', true)->where('open_play_group_id', $beginner->id)->count())->toBe(2)
        ->and(OpenPlayTeam::query()->where('is_playoff_team', true)->where('open_play_group_id', $advanced->id)->count())->toBe(4)
        ->and(OpenPlayMatch::query()->where('stage', 'playoff')->whereNull('open_play_group_id')->count())->toBe(0);
});

test('a group goes to its playoffs by itself once its players have their games', function (): void {
    levelledPlayers(4, 'beginner');
    saveTwoGroups(['games_per_player' => 1] + bracketSettings(['auto_generate' => true]))->assertOk();
    $match = OpenPlayMatch::query()->sole();

    finishPlayoffMatch($match);

    expect(playGroup('Beginner')->competitionStage()->value)->toBe('playoffs')
        ->and(OpenPlayMatch::query()->where('stage', 'playoff')->sole()->open_play_group_id)->toBe(playGroup('Beginner')->id);
});

test('a playoff setup that cannot work is refused', function (array $settings, string $field): void {
    saveTwoGroups(bracketSettings($settings))->assertUnprocessable()->assertJsonValidationErrors("groups.0.playoff_config.{$field}");
})->with([
    'partners not decided' => [['pairing_strategy' => null], 'pairing_strategy'],
    'an odd number of doubles players' => [['qualify_count' => 5], 'qualify_count'],
    'one doubles team' => [['qualify_count' => 2], 'qualify_count'],
    'an unknown format' => [['format' => 'swiss'], 'format'],
    'an unknown tiebreaker' => [['tiebreakers' => ['luck']], 'tiebreakers.0'],
]);

test('groups are only compared in one bracket when the host lets them play together', function (): void {
    pauseAutomation();
    $this->session->update(['playoff_config' => ['enabled' => true, 'qualify_count' => 4]]);
    levelledPlayers(4, 'beginner');
    levelledPlayers(4, 'advanced');
    saveTwoGroups()->assertOk();

    $this->postJson(groupSessionUrl('playoffs/bracket'))->assertUnprocessable();
    $this->postJson(groupSessionUrl('playoffs/bracket'), ['group_id' => playGroup('Beginner')->id])->assertUnprocessable();

    saveTwoGroups(settings: ['allow_mixed' => true])->assertOk();
    $this->postJson(groupSessionUrl('playoffs/bracket'))->assertCreated();
});

test('locked group standings protect the results behind them only', function (): void {
    pauseAutomation();
    [$a, $b, $c, $d] = levelledPlayers(4, 'beginner');
    [$e, $f, $g, $h] = levelledPlayers(4, 'advanced');
    saveTwoGroups(bracketSettings())->assertOk();
    $locked = groupResult(playGroup('Beginner'), [$a, $b], [$c, $d], '11-4');
    $open = groupResult(playGroup('Advanced'), [$e, $f], [$g, $h], '11-4');
    $this->postJson(groupSessionUrl('playoffs/bracket'), ['group_id' => playGroup('Beginner')->id])->assertCreated();

    $correction = ['team_a_score' => 5, 'team_b_score' => 11, 'reason' => 'Sides were swapped'];
    $this->postJson(groupSessionUrl("matches/{$locked->id}/corrections"), $correction)->assertConflict();
    $this->postJson(groupSessionUrl("matches/{$open->id}/corrections"), $correction)->assertOk();
    expect($open->fresh()->winner_side)->toBe(1);
});

test('a player in a running bracket cannot move, and the group and its settings stay', function (): void {
    pauseAutomation();
    $players = levelledPlayers(8, 'beginner');
    saveTwoGroups(bracketSettings(['qualify_count' => 8]))->assertOk();
    $group = playGroup('Beginner');
    $this->postJson(groupSessionUrl('playoffs/bracket'), ['group_id' => $group->id])->assertCreated();
    $waiting = OpenPlayMatch::query()->where('stage', 'playoff')->where('round_number', 1)->whereNull('court_id')->firstOrFail();

    $this->putJson(groupSessionUrl("participants/{$waiting->team_a[0]}/group"), ['group_id' => playGroup('Advanced')->id, 'reason' => 'x'])
        ->assertConflict();
    $this->putJson(groupSessionUrl('groups'), ['groups' => []])->assertConflict();

    saveTwoGroups(['id' => $group->id] + bracketSettings(['format' => 'double_elimination']), ['id' => playGroup('Advanced')->id])->assertOk();
    expect($group->fresh()->playoff_config['format'])->toBe('single_elimination')
        ->and($players[0]->fresh()->open_play_group_id)->toBe($group->id);
});

test('a paused court finishes its match and then gets no more until it is opened', function (string $status): void {
    levelledPlayers(8, 'beginner');
    saveTwoGroups()->assertOk();
    $court = $this->courts[0];
    $match = OpenPlayMatch::query()->where('court_id', $court->id)->sole();
    $url = groupSessionUrl("courts/{$court->id}/status");

    $this->patchJson($url, ['status' => $status, 'reason' => 'Wet floor'])
        ->assertOk()->assertJsonPath('data.status', 'in_play')->assertJsonPath('data.hold_status', $status);
    finishPlayoffMatch($match);

    $dashboard = collect($this->getJson(groupSessionUrl('dashboard'))->json('data.courts'))->firstWhere('court_id', (string) $court->id);
    expect($dashboard)->toMatchArray(['status' => $status, 'hold_reason' => 'Wet floor', 'current_match' => null])
        ->and(OpenPlayMatch::query()->count())->toBe(1);

    // Nor can the host put one there by hand.
    $waiting = OpenPlayParticipant::query()->where('open_play_session_id', $this->session->id)->limit(4)->pluck('id')->all();
    $this->postJson(groupSessionUrl('manual-match'), ['court_id' => $court->id, 'participant_ids' => $waiting])->assertUnprocessable();

    $this->patchJson($url, ['status' => 'available'])->assertOk();
    expect(OpenPlayMatch::query()->count())->toBe(2)
        ->and($this->session->courtAllocations()->where('court_id', $court->id)->sole())
        ->status->toBe(CourtAllocationStatus::InPlay)
        ->hold_status->toBeNull()
        ->hold_reason->toBeNull()
        ->and(AuditLog::query()->where('action', 'open_play.court.status_changed')->count())->toBe(2);
})->with(['paused', 'maintenance', 'closed']);

test('only the host changes a court, to a real status, in their own session', function (): void {
    $url = groupSessionUrl("courts/{$this->courts[0]->id}/status");
    $elsewhere = Court::factory()->create();

    $this->patchJson($url, ['status' => 'in_play'])->assertUnprocessable();
    $this->patchJson(groupSessionUrl("courts/{$elsewhere->id}/status"), ['status' => 'paused'])->assertNotFound();
    $this->actingAs(User::factory()->create(), 'sanctum')->patchJson($url, ['status' => 'paused'])->assertForbidden();
});

test('a group from another session is refused', function (): void {
    saveTwoGroups()->assertOk();
    $other = OpenPlayGroup::query()->create(['open_play_session_id' => OpenPlaySession::factory()->create()->id, 'name' => 'Elsewhere']);

    $this->getJson(groupSessionUrl("qualifying-status?group_id={$other->id}"))->assertUnprocessable();
    $this->postJson(groupSessionUrl('playoffs/bracket'), ['group_id' => $other->id])->assertUnprocessable();
});

test('guests of the live page see group standings and brackets without private names', function (): void {
    pauseAutomation();
    [$a, $b, $c, $d] = levelledPlayers(4, 'beginner');
    $a->user->update(['name' => 'Hidden Harper']);
    PlayerProfile::query()->where('user_id', $a->user_id)->update(['visibility' => 'private']);
    saveTwoGroups(bracketSettings())->assertOk();
    groupResult(playGroup('Beginner'), [$a, $b], [$c, $d], '11-4');
    $this->postJson(groupSessionUrl('playoffs/bracket'), ['group_id' => playGroup('Beginner')->id])->assertCreated();
    $this->session->update(['slug' => 'group-night', 'visibility' => 'public']);
    app('auth')->forgetGuards();

    $response = $this->getJson('/api/v1/public/open-play/group-night/live')->assertOk()
        ->assertJsonPath('data.group_standings.0.players.0.wins', 1)
        ->assertJsonPath('data.group_playoffs.0.name', 'Beginner Championship');
    expect($response->getContent())->not->toContain('Harper');
});
