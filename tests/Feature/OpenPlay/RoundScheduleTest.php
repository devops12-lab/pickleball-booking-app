<?php

use App\Enums\CourtAllocationStatus;
use App\Models\Court;
use App\Models\OpenPlayCourtAllocation;
use App\Models\OpenPlayGroup;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySchedule;
use App\Models\OpenPlayScheduleMatch;
use App\Models\OpenPlaySession;
use App\Models\OpenPlayTeam;
use App\Models\PlayerProfile;
use App\Models\User;
use App\Services\OpenPlay\AutoPlanner;
use App\Services\OpenPlay\ParticipantManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->host = User::factory()->create();
    $this->session = OpenPlaySession::factory()->inProgress()->create([
        'host_id' => $this->host->id,
        'organizer_type' => 'personal',
        'organizer_id' => $this->host->id,
        'play_mode' => 'doubles',
        'match_format' => 'round_robin',
        'max_participants' => 60,
        'min_rest_minutes' => 0,
        'max_qualifying_games' => null,
        'starts_at' => now(),
        'ends_at' => now()->addHours(4),
    ]);
    $this->courts = Court::factory()->count(2)->create(['tenant_id' => $this->session->tenant_id]);
    $this->session->update(['court_id' => $this->courts[0]->id]);
    $this->session->courts()->sync($this->courts->modelKeys());
    $this->actingAs($this->host, 'sanctum');
});

/** @return Collection<int, OpenPlayParticipant> */
function scheduledPlayers(int $count, string $level = 'beginner'): Collection
{
    return collect(range(1, $count))->map(function () use ($level): OpenPlayParticipant {
        $user = User::factory()->create();
        PlayerProfile::query()->updateOrCreate(['user_id' => $user->id], ['display_name' => $user->name, 'skill_level' => $level]);

        return OpenPlayParticipant::factory()->waiting()->create(['open_play_session_id' => test()->session->id, 'user_id' => $user->id]);
    });
}

function scheduleUrl(string $path = ''): string
{
    return '/api/v1/open-play/'.test()->session->id.'/schedule'.$path;
}

/** @return array<string, mixed> The first line's preview. */
function previewLine(array $line = []): array
{
    return test()->postJson(scheduleUrl('/preview'), ['lines' => [$line + ['group_id' => null]]])->assertOk()->json('data.0');
}

/** What the screen sends back to save a preview. */
function savedLine(array $preview): array
{
    return ['group_id' => $preview['group_id'], 'seed' => $preview['seed'], 'token' => $preview['token']] + $preview['settings'];
}

function saveSchedule(array $line = []): TestResponse
{
    return test()->putJson(scheduleUrl(), ['lines' => [savedLine(previewLine($line))]]);
}

function finishScheduled(OpenPlayMatch $match): void
{
    $base = '/api/v1/open-play/'.test()->session->id."/matches/{$match->id}";
    test()->postJson("{$base}/start")->assertOk();
    test()->postJson("{$base}/complete", ['winner_side' => 0, 'team_a_score' => 11, 'team_b_score' => 6])->assertOk();
}

/** @return Collection<int, OpenPlayMatch> */
function calledScheduled(): Collection
{
    return OpenPlayMatch::query()->where('open_play_session_id', test()->session->id)->where('status', 'called')->orderBy('id')->get();
}

test('a preview shows the whole plan and saves nothing', function (): void {
    scheduledPlayers(9);

    $preview = previewLine(['target' => 'rounds', 'amount' => 9, 'minutes' => 15, 'break' => 5]);

    expect($preview)->toMatchArray(['format' => 'rotating', 'problems' => [], 'group_id' => null])
        ->and($preview['summary'])->toMatchArray([
            'players' => 9, 'courts' => 2, 'rounds' => 9, 'matches' => 18, 'games_min' => 8, 'games_max' => 8,
            'court_use' => 100, 'minutes' => 175, 'longest_rest' => 1,
        ])
        ->and($preview['rounds'][0]['matches'])->toHaveCount(2)
        ->and($preview['rounds'][0]['resting'])->toHaveCount(1)
        ->and(OpenPlaySchedule::query()->count())->toBe(0)
        ->and(OpenPlayMatch::query()->count())->toBe(0);
});

test('the same seed previews the same schedule', function (): void {
    scheduledPlayers(8);
    $line = ['target' => 'rounds', 'amount' => 5, 'seed' => 77];

    expect(previewLine($line)['rounds'])->toBe(previewLine($line)['rounds'])
        ->and(previewLine($line)['rounds'])->not->toBe(previewLine(['seed' => 78] + $line)['rounds']);
});

test('impossible settings are explained with choices that work', function (int $players, array $line, string $message, ?array $option): void {
    scheduledPlayers($players);
    $preview = previewLine($line);

    expect($preview['rounds'])->toBe([])
        ->and($preview['problems'][0]['message'])->toContain($message)
        ->and($preview['problems'][0]['options'][0] ?? null)->toBe($option);

    if ($option !== null) {
        expect(previewLine(['target' => $option['target'], 'amount' => $option['amount']] + $line)['problems'])->toBe([]);
    }

    $this->putJson(scheduleUrl(), ['lines' => [savedLine($preview)]])->assertUnprocessable();
    expect(OpenPlaySchedule::query()->count())->toBe(0);
})->with([
    'too few players' => [3, ['target' => 'rounds', 'amount' => 3], 'at least 4 players', null],
    'games that cannot come out even' => [10, ['target' => 'games', 'amount' => 3], "can't all play exactly 3 games", ['label' => '2 games each', 'target' => 'games', 'amount' => 2]],
    'more than the time allows' => [8, ['target' => 'rounds', 'amount' => 20, 'minutes' => 20, 'break' => 0], 'need about 400 minutes', ['label' => '11 rounds', 'target' => 'rounds', 'amount' => 11]],
]);

test('saving calls the first round and results bring on the next matches', function (): void {
    scheduledPlayers(8);
    saveSchedule(['target' => 'rounds', 'amount' => 4])->assertOk()->assertJsonPath('data.0.rounds.0.matches.0.state', 'live');

    $slots = OpenPlayScheduleMatch::query()->orderBy('id')->get()->map(fn ($slot): array => [$slot->team_a, $slot->team_b])->all();
    $played = 0;

    while (($match = calledScheduled()->first()) !== null) {
        $busy = calledScheduled()->flatMap(fn (OpenPlayMatch $m): array => $m->allPlayerIds());
        expect($busy->duplicates()->all())->toBe([])->and(calledScheduled()->pluck('court_id')->duplicates()->all())->toBe([]);
        finishScheduled($match);
        expect(++$played)->toBeLessThanOrEqual(8);
    }

    // Every official match is one of the planned ones, once, and nothing else was made up.
    $official = OpenPlayScheduleMatch::query()->with('match')->orderBy('id')->get();
    expect($played)->toBe(8)
        ->and(OpenPlayMatch::query()->count())->toBe(8)
        ->and($official->map(fn ($slot): array => [$slot->match->team_a, $slot->match->team_b])->all())->toEqual($slots)
        ->and($official->every(fn ($slot): bool => (int) $slot->match->round_number === $slot->round_number))->toBeTrue();
});

/** Four players a match, by their place in the list. */
function handMadeSchedule(Collection $players, array $rounds): void
{
    $schedule = OpenPlaySchedule::query()->create([
        'open_play_session_id' => test()->session->id, 'format' => 'rotating', 'seed' => 1,
        'settings' => ['target' => 'rounds', 'amount' => count($rounds), 'minutes' => 15, 'break' => 3, 'synchronized' => false],
    ]);

    foreach ($rounds as $round => $matches) {
        foreach ($matches as $position => $places) {
            $ids = array_map(fn (int $place): int => $players[$place - 1]->id, $places);
            $schedule->slots()->create(['round_number' => $round + 1, 'position' => $position + 1, 'team_a' => array_slice($ids, 0, 2), 'team_b' => array_slice($ids, 2)]);
        }
    }
}

test('a slow court never leaves the other court empty', function (): void {
    $players = scheduledPlayers(12);
    // Both round 2 matches need someone from the slow first match.
    handMadeSchedule($players, [
        [[1, 2, 3, 4], [5, 6, 7, 8]],
        [[1, 5, 9, 10], [2, 6, 11, 12]],
        [[7, 8, 9, 11], [1, 2, 3, 4]],
    ]);
    app(AutoPlanner::class)->plan($this->session->fresh());
    $slow = calledScheduled()->first();

    finishScheduled(calledScheduled()->last());

    expect(calledScheduled())->toHaveCount(2)
        ->and(calledScheduled()->last()->round_number)->toBe(3)
        ->and($slow->fresh()->status->value)->toBe('called');
});

test('a match only comes forward from the next two rounds', function (): void {
    $players = scheduledPlayers(12);
    $together = [[1, 5, 9, 10], [2, 6, 11, 12]];
    handMadeSchedule($players, [[[1, 2, 3, 4], [5, 6, 7, 8]], $together, $together, [[7, 8, 9, 11]]]);
    app(AutoPlanner::class)->plan($this->session->fresh());

    finishScheduled(calledScheduled()->last());

    expect(calledScheduled())->toHaveCount(1);
});

test('rounds played together wait for every court', function (): void {
    scheduledPlayers(12);
    saveSchedule(['target' => 'rounds', 'amount' => 6, 'synchronized' => true])->assertOk();

    finishScheduled(calledScheduled()->last());
    expect(calledScheduled())->toHaveCount(1);

    finishScheduled(calledScheduled()->first());
    expect(calledScheduled()->pluck('round_number')->all())->toBe([2, 2]);
});

test('rebuilding keeps results and matches on court and brings in a late player', function (): void {
    scheduledPlayers(8);
    saveSchedule(['target' => 'rounds', 'amount' => 5])->assertOk();
    finishScheduled(calledScheduled()->first());
    finishScheduled(calledScheduled()->first());
    $kept = OpenPlayMatch::query()->orderBy('id')->get()->map->only(['id', 'team_a', 'team_b', 'status', 'score'])->all();
    $late = scheduledPlayers(1)->first();

    $board = $this->getJson('/api/v1/open-play/'.$this->session->id.'/dashboard')->assertOk();
    expect($board->json('data.schedules.0'))->toMatchArray(['done' => 2, 'total' => 10, 'unscheduled' => 1, 'blocked' => 0]);

    saveSchedule(['target' => 'rounds', 'amount' => 6])->assertOk()->assertJsonPath('data.0.version', 2);

    expect(OpenPlayMatch::query()->whereKey(array_column($kept, 'id'))->orderBy('id')->get()->map->only(['id', 'team_a', 'team_b', 'status', 'score'])->all())->toEqual($kept)
        ->and(OpenPlayScheduleMatch::query()->get()->filter(fn ($slot): bool => in_array($late->id, $slot->playerIds(), true)))->not->toBeEmpty()
        ->and(OpenPlaySchedule::query()->count())->toBe(1);
    $this->assertDatabaseHas('audit_logs', ['action' => 'open_play.schedule.rebuilt', 'user_id' => $this->host->id]);
});

test('a preview made before something changed is not saved', function (): void {
    scheduledPlayers(8);
    $line = savedLine(previewLine(['target' => 'rounds', 'amount' => 4]));
    scheduledPlayers(1);

    $this->putJson(scheduleUrl(), ['lines' => [$line]])->assertConflict();
    expect(OpenPlaySchedule::query()->count())->toBe(0);
});

test('a player who leaves blocks only their own matches', function (): void {
    $players = scheduledPlayers(9);
    saveSchedule(['target' => 'rounds', 'amount' => 6])->assertOk();
    $busy = calledScheduled()->flatMap(fn (OpenPlayMatch $m): array => $m->allPlayerIds());
    $gone = $players->first(fn (OpenPlayParticipant $p): bool => ! $busy->contains($p->id));
    app(ParticipantManager::class)->withdraw($gone, $this->host->id);

    for ($i = 0; $i < 12 && calledScheduled()->isNotEmpty(); $i++) {
        finishScheduled(calledScheduled()->first());
    }

    $board = $this->getJson('/api/v1/open-play/'.$this->session->id.'/dashboard')->json('data.schedules.0');
    expect($board['blocked'])->toBeGreaterThan(0)->toBe($board['open'])
        ->and(OpenPlayMatch::query()->get()->contains(fn (OpenPlayMatch $m): bool => in_array($gone->id, $m->allPlayerIds(), true)))->toBeFalse();

    $preview = previewLine(['target' => 'rounds', 'amount' => 3]);
    expect($preview['summary']['players'])->toBe(8);
});

test('a closed court is left out', function (): void {
    scheduledPlayers(8);
    OpenPlayCourtAllocation::query()->create([
        'open_play_session_id' => $this->session->id, 'court_id' => $this->courts[1]->id,
        'status' => CourtAllocationStatus::Maintenance, 'version' => 1,
    ]);

    expect(previewLine(['target' => 'rounds', 'amount' => 4])['summary'])->toMatchArray(['courts' => 1, 'matches' => 4]);
    saveSchedule(['target' => 'rounds', 'amount' => 4])->assertOk();
    expect(calledScheduled()->pluck('court_id')->all())->toBe([$this->courts[0]->id]);
});

test('a host can skip, put back and play a match out of turn', function (): void {
    scheduledPlayers(8);
    $this->session->update(['automation_paused' => true]);
    saveSchedule(['target' => 'rounds', 'amount' => 3])->assertOk();
    [$first, , $third] = OpenPlayScheduleMatch::query()->orderBy('id')->get()->all();

    $this->postJson(scheduleUrl("/matches/{$first->id}/skip"))->assertOk()->assertJsonPath('data.0.rounds.0.matches.0.state', 'skipped');
    $this->postJson(scheduleUrl("/matches/{$first->id}/play"))->assertConflict();
    $this->postJson(scheduleUrl("/matches/{$first->id}/restore"))->assertOk()->assertJsonPath('data.0.rounds.0.matches.0.state', 'planned');
    $this->postJson(scheduleUrl("/matches/{$third->id}/play"))->assertOk();
    $this->postJson(scheduleUrl("/matches/{$third->id}/skip"))->assertConflict();

    expect(calledScheduled())->toHaveCount(1)->and($third->fresh()->open_play_match_id)->toBe(calledScheduled()->first()->id);
});

test('matches already on court from the queue finish first', function (): void {
    scheduledPlayers(8);
    app(AutoPlanner::class)->plan($this->session->fresh());

    expect(previewLine(['target' => 'rounds', 'amount' => 4])['warnings'])->toContain('2 matches from the queue finish first. The schedule starts as their courts free up.');
    saveSchedule(['target' => 'rounds', 'amount' => 4])->assertOk()->assertJsonPath('data.0.rounds.0.matches.0.state', 'planned');

    finishScheduled(calledScheduled()->first());
    finishScheduled(calledScheduled()->first());
    expect(OpenPlayScheduleMatch::query()->whereNotNull('open_play_match_id')->count())->toBeGreaterThan(0);
});

test('removing a schedule keeps its matches and goes back to the queue', function (): void {
    scheduledPlayers(8);
    saveSchedule(['target' => 'rounds', 'amount' => 3])->assertOk();
    finishScheduled(calledScheduled()->first());

    $this->deleteJson(scheduleUrl())->assertOk()->assertJsonPath('data', []);

    expect(OpenPlayScheduleMatch::query()->whereNull('open_play_match_id')->count())->toBe(0)
        ->and(OpenPlayMatch::query()->where('status', 'completed')->count())->toBe(1)
        ->and(OpenPlaySchedule::query()->sole()->ended_at)->not->toBeNull();
});

test('fixed teams meet every other team once and partners never change', function (): void {
    $this->session->update(['team_mode' => 'fixed_partners']);
    $players = scheduledPlayers(9);
    $teams = $players->take(8)->chunk(2)->map(function (Collection $pair): array {
        $team = OpenPlayTeam::query()->create(['open_play_session_id' => $this->session->id, 'name' => 'Team '.$pair->first()->id, 'is_playoff_team' => false]);
        $pair->each(fn (OpenPlayParticipant $p) => $team->members()->create(['open_play_participant_id' => $p->id]));

        return $pair->pluck('id')->sort()->values()->all();
    })->values()->all();

    $preview = previewLine(['target' => 'everyone']);
    expect($preview['format'])->toBe('fixed')
        ->and($preview['summary'])->toMatchArray(['matches' => 6, 'rounds' => 3, 'games_min' => 3, 'games_max' => 3])
        ->and($preview['warnings'][0])->toContain('1 player has no team');

    saveSchedule(['target' => 'everyone'])->assertOk();
    OpenPlayScheduleMatch::query()->get()->each(fn ($slot) => expect($teams)->toContain($slot->team_a)->toContain($slot->team_b));
});

test('singles play one against one', function (): void {
    $this->session->update(['play_mode' => 'singles']);
    scheduledPlayers(5);

    expect(previewLine(['target' => 'everyone'])['summary'])->toMatchArray(['matches' => 10, 'rounds' => 5, 'games_min' => 4, 'games_max' => 4]);
    saveSchedule(['target' => 'everyone'])->assertOk();
    expect(calledScheduled()->first()->team_a)->toHaveCount(1);
});

test('each skill group has its own schedule, courts and pace', function (): void {
    scheduledPlayers(5, 'beginner');
    scheduledPlayers(6, 'advanced');
    $this->putJson('/api/v1/open-play/'.$this->session->id.'/groups', ['assignment' => 'automatic', 'groups' => [
        ['name' => 'Beginner', 'levels' => ['beginner'], 'court_ids' => [$this->courts[0]->id], 'auto_match' => false],
        ['name' => 'Advanced', 'levels' => ['advanced'], 'court_ids' => [$this->courts[1]->id], 'auto_match' => false],
    ]])->assertOk();
    [$beginner, $advanced] = OpenPlayGroup::query()->orderBy('id')->get()->all();

    $this->postJson(scheduleUrl('/preview'), ['lines' => [['group_id' => null]]])->assertUnprocessable();
    $previews = $this->postJson(scheduleUrl('/preview'), ['lines' => [
        ['group_id' => $beginner->id, 'target' => 'rounds', 'amount' => 5],
        ['group_id' => $advanced->id, 'target' => 'rounds', 'amount' => 6],
    ]])->assertOk()->json('data');
    $this->putJson(scheduleUrl(), ['lines' => array_map(savedLine(...), $previews)])->assertOk()->assertJsonCount(2, 'data');

    $groupOf = $this->session->participants()->pluck('open_play_group_id', 'id');

    foreach (OpenPlaySchedule::query()->with('slots')->get() as $schedule) {
        expect($schedule->slots->flatMap(fn ($slot): array => $slot->playerIds())->map(fn (int $id) => (int) $groupOf[$id])->unique()->values()->all())->toBe([(int) $schedule->open_play_group_id])
            ->and($schedule->slots->pluck('court_id')->unique()->all())->toBe(OpenPlayGroup::query()->find($schedule->open_play_group_id)->courtIds());
    }

    // Removing the groups ends their schedules.
    $this->putJson('/api/v1/open-play/'.$this->session->id.'/groups', ['assignment' => 'automatic', 'groups' => []])->assertOk();
    expect(OpenPlaySchedule::query()->whereNull('ended_at')->count())->toBe(0);
});

test('only the host changes a schedule and players can read it', function (): void {
    $player = scheduledPlayers(8)->first();
    $line = savedLine(previewLine(['target' => 'rounds', 'amount' => 3]));
    $this->putJson(scheduleUrl(), ['lines' => [$line]])->assertOk();
    $slot = OpenPlayScheduleMatch::query()->latest('id')->first();

    $this->actingAs($player->user, 'sanctum');
    $this->getJson(scheduleUrl())->assertOk()->assertJsonCount(3, 'data.0.rounds');
    $this->postJson(scheduleUrl('/preview'), ['lines' => [$line]])->assertForbidden();
    $this->putJson(scheduleUrl(), ['lines' => [$line]])->assertForbidden();
    $this->deleteJson(scheduleUrl())->assertForbidden();
    $this->postJson(scheduleUrl("/matches/{$slot->id}/skip"))->assertForbidden();
});

test('a match from another session cannot be changed here', function (): void {
    scheduledPlayers(8);
    saveSchedule(['target' => 'rounds', 'amount' => 3])->assertOk();
    $slot = OpenPlayScheduleMatch::query()->latest('id')->first();
    $other = OpenPlaySession::factory()->inProgress()->create(['host_id' => $this->host->id, 'organizer_type' => 'personal', 'organizer_id' => $this->host->id]);

    $this->postJson("/api/v1/open-play/{$other->id}/schedule/matches/{$slot->id}/skip")->assertNotFound();
});

test('a session without a schedule still matches from its queue', function (): void {
    scheduledPlayers(8);
    app(AutoPlanner::class)->plan($this->session->fresh());

    expect(calledScheduled())->toHaveCount(2)->and($this->getJson(scheduleUrl())->assertOk()->json('data'))->toBe([]);
});

test('a player with a limited profile shows only a first name to others', function (): void {
    $players = scheduledPlayers(4);
    $players[0]->user->update(['name' => 'Rosa Hiddenname']);
    PlayerProfile::query()->where('user_id', $players[0]->user_id)->update(['visibility' => 'private']);
    saveSchedule(['target' => 'rounds', 'amount' => 3])->assertOk()->assertSee('Rosa Hiddenname');

    $this->actingAs($players[0]->user->fresh(), 'sanctum')->getJson(scheduleUrl())->assertOk()->assertSee('Rosa Hiddenname');
    $this->actingAs($players[1]->user, 'sanctum')->getJson(scheduleUrl())->assertOk()->assertSee('Rosa')->assertDontSee('Hiddenname');
});
