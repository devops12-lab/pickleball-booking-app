<?php

use App\Enums\MatchLifecycleStatus;
use App\Models\Court;
use App\Models\OpenPlayGroup;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Models\OpenPlayTeam;
use App\Models\PlayerProfile;
use App\Models\User;
use App\Services\OpenPlay\FixedPairs;
use App\Services\OpenPlay\MatchLifecycleManager;
use App\Services\OpenPlay\PostMatchProcessor;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->host = User::factory()->create();
    $this->session = OpenPlaySession::factory()->create([
        'host_id' => $this->host->id,
        'organizer_type' => 'personal',
        'organizer_id' => $this->host->id,
        'status' => 'registration_open',
        'play_mode' => 'doubles',
        'team_mode' => 'ad_hoc',
        'match_format' => 'round_robin',
        'automation_mode' => 'full_auto',
        'max_consecutive_games' => null,
        'max_participants' => 60,
    ]);
    $this->courts = Court::factory()->count(2)->create(['tenant_id' => $this->session->tenant_id]);
    $this->session->update(['court_id' => $this->courts[0]->id]);
    $this->session->courts()->sync($this->courts->modelKeys());
    $this->actingAs($this->host, 'sanctum');
});

function bracketUrl(string $path): string
{
    return '/api/v1/open-play/'.test()->session->id.'/'.$path;
}

/** @return list<OpenPlayParticipant> */
function herePlayers(int $count, string $level = 'beginner', bool $came = true): array
{
    return array_map(function () use ($level, $came): OpenPlayParticipant {
        $user = User::factory()->create();
        PlayerProfile::query()->updateOrCreate(['user_id' => $user->id], ['display_name' => $user->name, 'skill_level' => $level]);

        return OpenPlayParticipant::factory()->create([
            'open_play_session_id' => test()->session->id, 'user_id' => $user->id,
            'status' => $came ? 'checked_in' : 'registered', 'participant_state' => $came ? 'checked_in' : 'registered',
        ]);
    }, range(1, $count));
}

function bracketRules(array $config = [], ?int $games = 1): array
{
    return ['games_per_player' => $games, 'playoff_config' => [
        'enabled' => true, 'qualify_count' => 64, 'format' => 'single_elimination', 'pairing_strategy' => 'balanced_seed',
        'auto_generate' => true, 'entry' => $games === null ? 'straight' : 'stats', ...$config,
    ]];
}

function wholeSessionBracket(array $config = [], ?int $games = 1, array $session = []): void
{
    test()->session->update(['max_qualifying_games' => $games, 'playoff_config' => bracketRules($config, $games)['playoff_config'], ...$session]);
}

/** Court 1 for the first levels, court 2 for the others, the way the form sends it. */
function splitCourts(array $one, array $two, array $rules): void
{
    test()->putJson(bracketUrl('groups'), ['assignment' => 'automatic', 'groups' => [
        [...$rules, 'name' => 'Low', 'levels' => $one, 'court_ids' => [test()->courts[0]->id]],
        [...$rules, 'name' => 'High', 'levels' => $two, 'court_ids' => [test()->courts[1]->id]],
    ]])->assertOk();
}

function levelGroup(string $name): OpenPlayGroup
{
    return OpenPlayGroup::query()->where('open_play_session_id', test()->session->id)->where('name', $name)->sole();
}

function startPlay(): void
{
    test()->postJson(bracketUrl('start'))->assertOk();
}

/** Play what is on court, one line only when a group is given, until nothing is left or a bracket starts. */
function playOn(?OpenPlayGroup $group = null, string $stage = 'qualifying', int $most = 60): void
{
    while ($most-- > 0) {
        $match = OpenPlayMatch::query()
            ->where('open_play_session_id', test()->session->id)
            ->where('stage', $stage)
            ->where('status', MatchLifecycleStatus::Called)
            ->when($group !== null, fn ($query) => $query->where('open_play_group_id', $group->id))
            ->orderBy('id')->first();

        if ($match === null) {
            return;
        }

        app(MatchLifecycleManager::class)->submitQuickResult($match, '11-5', 0, test()->host->id);
        app(PostMatchProcessor::class)->process($match->fresh(), test()->host->id);
    }
}

function bracketMatches(?OpenPlayGroup $group = null)
{
    return OpenPlayMatch::query()->where('open_play_session_id', test()->session->id)->where('stage', 'playoff')
        ->when($group !== null, fn ($query) => $query->where('open_play_group_id', $group->id));
}

/** @return list<int> */
function bracketPlayers(?OpenPlayGroup $group = null): array
{
    return OpenPlayTeam::query()->where('open_play_session_id', test()->session->id)->where('is_playoff_team', true)
        ->when($group !== null, fn ($query) => $query->where('open_play_group_id', $group->id))
        ->with('members')->get()->flatMap(fn (OpenPlayTeam $team) => $team->members->pluck('open_play_participant_id'))
        ->map(fn ($id): int => (int) $id)->sort()->values()->all();
}

function idsOf(array $players): array
{
    return collect($players)->map(fn (OpenPlayParticipant $p): int => (int) $p->id)->sort()->values()->all();
}

test('each level plays to its own bracket and champion on its own court', function (array $one, array $two): void {
    $low = [...herePlayers(4, $one[0]), ...herePlayers(4, end($one))];
    $high = [...herePlayers(4, $two[0]), ...herePlayers(4, end($two))];
    splitCourts($one, $two, bracketRules(games: 2));
    startPlay();
    [$lowGroup, $highGroup] = [levelGroup('Low'), levelGroup('High')];

    playOn($lowGroup);
    expect($lowGroup->fresh()->competitionStage()->value)->toBe('playoffs')
        ->and($highGroup->fresh()->competitionStage()->value)->toBe('qualifying')
        ->and(bracketPlayers($lowGroup))->toBe(idsOf($low));

    playOn($lowGroup, 'playoff');
    expect($lowGroup->fresh()->competitionStage()->value)->toBe('completed')
        ->and($highGroup->fresh()->competitionStage()->value)->toBe('qualifying');

    playOn($highGroup);
    playOn($highGroup, 'playoff');
    expect($highGroup->fresh()->competitionStage()->value)->toBe('completed')
        ->and(bracketPlayers($highGroup))->toBe(idsOf($high))
        ->and(bracketMatches($lowGroup)->whereNotNull('court_id')->distinct()->pluck('court_id')->all())->toBe([$this->courts[0]->id])
        ->and(bracketMatches($highGroup)->whereNotNull('court_id')->distinct()->pluck('court_id')->all())->toBe([$this->courts[1]->id])
        ->and(bracketMatches()->whereNull('open_play_group_id')->exists())->toBeFalse();
})->with([
    'one level each' => [['novice'], ['beginner']],
    'two levels each' => [['beginner', 'novice'], ['advanced', 'pro']],
]);

test('someone who never came does not hold up the bracket', function (bool $isSplit): void {
    $came = herePlayers(4);
    herePlayers(1, came: false);
    $isSplit ? splitCourts(['beginner'], ['pro'], bracketRules()) : wholeSessionBracket();
    startPlay();
    playOn();

    expect(bracketPlayers())->toBe(idsOf($came))->and(bracketMatches()->count())->toBe(1);
})->with(['whole session' => false, 'courts by level' => true]);

test('the bracket starts when the last players cannot make another match', function (): void {
    herePlayers(6);
    wholeSessionBracket(games: 3);
    startPlay();
    playOn();

    expect($this->session->fresh()->competitionStage()->value)->toBe('playoffs')
        ->and(count(bracketPlayers()))->toBe(6);
});

test('singles players go through on their results', function (): void {
    herePlayers(4);
    wholeSessionBracket(['qualify_count' => 2], 1, ['play_mode' => 'singles']);
    startPlay();
    playOn();

    $winners = OpenPlayMatch::query()->where('stage', 'qualifying')->get()->map(fn (OpenPlayMatch $m): int => (int) $m->team_a[0])->sort()->values()->all();
    expect(bracketPlayers())->toBe($winners);
});

test('a singles bracket with more than one first match plays to a champion', function (bool $hasScorer): void {
    $players = herePlayers(4);
    wholeSessionBracket(['qualify_count' => 4], 1, ['play_mode' => 'singles']);
    startPlay();
    if ($hasScorer) {
        $this->patchJson(bracketUrl("courts/{$this->courts[0]->id}/scorer"), [
            'scoring_mode' => 'live_scorer', 'scorer_user_id' => User::factory()->create()->id,
        ])->assertOk();
    }
    playOn();

    expect(bracketPlayers())->toBe(idsOf($players))
        ->and(bracketMatches()->where('status', MatchLifecycleStatus::Called)->count())->toBe(2);

    playOn(null, 'playoff');
    expect($this->session->fresh()->competitionStage()->value)->toBe('completed');
})->with(['the host scores' => false, 'a court has a scorer' => true]);

test('with no games first, the bracket starts with the session', function (string $mode, bool $isSplit): void {
    $players = herePlayers(4);
    $this->session->update(['play_mode' => $mode]);
    $isSplit ? splitCourts(['beginner'], ['pro'], bracketRules(games: null)) : wholeSessionBracket(games: null);
    startPlay();

    expect(bracketPlayers())->toBe(idsOf($players))
        ->and(OpenPlayMatch::query()->where('stage', 'qualifying')->exists())->toBeFalse()
        ->and(bracketMatches()->where('status', MatchLifecycleStatus::Called)->exists())->toBeTrue();
})->with(['singles', 'doubles'])->with(['whole session' => false, 'courts by level' => true]);

test('one level with too few players does not hold up the other', function (): void {
    $players = herePlayers(4, 'beginner');
    herePlayers(1, 'pro');
    splitCourts(['beginner'], ['pro'], bracketRules(games: null));

    $this->postJson(bracketUrl('start'))->assertOk()->assertJsonPath('message', fn (string $m): bool => str_contains($m, 'The High bracket needs more players.'));
    expect(bracketPlayers())->toBe(idsOf($players))
        ->and(levelGroup('High')->competitionStage()->value)->toBe('playoff_pending');
});

test('fixed partners wait until the host has paired everyone, then the bracket starts by itself', function (bool $isSplit): void {
    $this->session->update(['team_mode' => 'fixed_partners']);
    $players = herePlayers(4);
    $isSplit ? splitCourts(['beginner'], ['pro'], bracketRules(games: null)) : wholeSessionBracket(games: null);
    FixedPairs::make($this->session, $players[0]->id, $players[3]->id);
    startPlay();
    expect(OpenPlayMatch::query()->count())->toBe(0);

    $this->postJson(bracketUrl('teams'), ['participant_ids' => [$players[1]->id, $players[2]->id]])->assertCreated();

    $match = bracketMatches()->sole();
    expect([$match->team_a, $match->team_b])->toEqualCanonicalizing([
        [$players[0]->id, $players[3]->id], [$players[1]->id, $players[2]->id],
    ]);
})->with(['whole session' => false, 'courts by level' => true]);

test('fixed partners go through together on their results, once everyone has a partner', function (): void {
    $this->session->update(['team_mode' => 'fixed_partners']);
    $players = herePlayers(5);
    wholeSessionBracket();
    FixedPairs::make($this->session, $players[0]->id, $players[2]->id);
    FixedPairs::make($this->session, $players[1]->id, $players[3]->id);
    startPlay();
    playOn();
    expect(bracketMatches()->exists())->toBeFalse();

    $this->postJson(bracketUrl("participants/{$players[4]->id}/withdraw"))->assertOk();
    $this->getJson(bracketUrl('dashboard'))->assertOk();

    $match = bracketMatches()->sole();
    expect([$match->team_a, $match->team_b])->toEqualCanonicalizing([
        [$players[0]->id, $players[2]->id], [$players[1]->id, $players[3]->id],
    ]);
});

test('the host picks the teams, and the bracket keeps them', function (bool $isStraight, bool $isSplit): void {
    $players = herePlayers(4);
    $rules = bracketRules(['auto_generate' => false], $isStraight ? null : 1);
    $isSplit ? splitCourts(['beginner'], ['pro'], $rules) : wholeSessionBracket(['auto_generate' => false], $isStraight ? null : 1);
    startPlay();
    playOn();
    $group = $isSplit ? levelGroup('Low') : null;
    expect(($group ?? $this->session->fresh())->competitionStage()->value)->toBe('playoff_pending')
        ->and(bracketMatches()->exists())->toBeFalse();

    $teams = [[$players[2]->id, $players[1]->id], [$players[0]->id, $players[3]->id]];
    $this->putJson(bracketUrl('playoffs/teams'), ['group_id' => $group?->id, 'teams' => $teams])->assertOk()->assertJsonCount(2, 'data.teams');
    $this->postJson(bracketUrl('playoffs/bracket'), ['group_id' => $group?->id])->assertCreated();

    $match = bracketMatches()->sole();
    expect([$match->team_a, $match->team_b])->toEqualCanonicalizing($teams);
    $this->putJson(bracketUrl('playoffs/teams'), ['group_id' => $group?->id, 'teams' => $teams])->assertUnprocessable();
})->with(['after games' => false, 'straight away' => true])->with(['whole session' => false, 'courts by level' => true]);

test('teams use every player who got through once', function (Closure $teams): void {
    $players = herePlayers(6);
    wholeSessionBracket(['auto_generate' => false, 'qualify_count' => 4], null);
    startPlay();
    $ids = idsOf($players);

    $this->putJson(bracketUrl('playoffs/teams'), ['teams' => $teams($ids)])->assertUnprocessable();
})->with([
    'the same player twice' => [fn (array $ids): array => [[$ids[0], $ids[1]], [$ids[0], $ids[2]]]],
    'someone who did not get through' => [fn (array $ids): array => [[$ids[0], $ids[1]], [$ids[2], $ids[5]]]],
    'someone left out' => [fn (array $ids): array => [[$ids[0], $ids[1]]]],
    'three on a team' => [fn (array $ids): array => [[$ids[0], $ids[1], $ids[2]], [$ids[3]]]],
]);

test('fixed partners and singles have no teams to pick, and only the host picks', function (): void {
    $players = herePlayers(4);
    wholeSessionBracket(['auto_generate' => false], null);
    $teams = ['teams' => [[$players[0]->id, $players[1]->id], [$players[2]->id, $players[3]->id]]];
    startPlay();

    $this->session->update(['team_mode' => 'fixed_partners']);
    $this->putJson(bracketUrl('playoffs/teams'), $teams)->assertUnprocessable();
    $this->session->update(['team_mode' => 'ad_hoc', 'play_mode' => 'singles']);
    $this->putJson(bracketUrl('playoffs/teams'), $teams)->assertUnprocessable();
    $this->actingAs(User::factory()->create(), 'sanctum')->putJson(bracketUrl('playoffs/teams'), $teams)->assertForbidden();
});
