<?php

use App\Enums\CompetitionStage;
use App\Models\Court;
use App\Models\OpenPlayGroup;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Models\OpenPlayTeam;
use App\Models\PlayerProfile;
use App\Models\User;
use App\Services\OpenPlay\FixedPairs;
use App\Services\OpenPlay\MatchmakingEngine;
use App\Support\OpenPlay\Matchup;
use App\Support\OpenPlay\StartChecks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->host = User::factory()->create();
    $this->session = OpenPlaySession::factory()->inProgress()->create([
        'host_id' => $this->host->id,
        'organizer_type' => 'personal',
        'organizer_id' => $this->host->id,
        'play_mode' => 'doubles',
        'team_mode' => 'fixed_partners',
        'match_format' => 'fair_queue',
        'max_participants' => 40,
    ]);
    $this->actingAs($this->host, 'sanctum');
});

function pairedPlayer(string $level = 'intermediate', array $attributes = []): OpenPlayParticipant
{
    $user = User::factory()->create();
    PlayerProfile::query()->updateOrCreate(['user_id' => $user->id], ['display_name' => $user->name, 'skill_level' => $level]);

    return OpenPlayParticipant::factory()->waiting()->create(['open_play_session_id' => test()->session->id, 'user_id' => $user->id, ...$attributes]);
}

/** First with last, so staying in line order would split everyone up. */
function pairOutsideIn(Collection $players): Collection
{
    return collect(range(0, intdiv($players->count(), 2) - 1))->map(function (int $i) use ($players): string {
        FixedPairs::make(test()->session, $players[$i]->id, $players[$players->count() - 1 - $i]->id);

        return pairKey([$players[$i]->id, $players[$players->count() - 1 - $i]->id]);
    });
}

function pairKey(array $ids): string
{
    sort($ids);

    return implode('-', $ids);
}

function pairsUrl(string $path): string
{
    return '/api/v1/open-play/'.test()->session->id.'/'.$path;
}

test('no way of matching splits fixed partners, and players without a partner wait', function (string $format, bool $hasGroup): void {
    $this->session->update(['match_format' => $format]);
    $group = $hasGroup ? OpenPlayGroup::query()->create(['open_play_session_id' => $this->session->id, 'name' => 'Everyone', 'sort_order' => 0]) : null;
    $players = collect(range(1, 8))->map(fn (int $i): OpenPlayParticipant => pairedPlayer($i % 2 ? 'beginner' : 'advanced', ['open_play_group_id' => $group?->id]));
    $pairs = pairOutsideIn($players);
    $alone = pairedPlayer(attributes: ['open_play_group_id' => $group?->id, 'queue_since' => now()->subDay()]);
    $courts = Court::factory()->count(2)->create(['tenant_id' => $this->session->tenant_id]);
    $engine = app(MatchmakingEngine::class);

    foreach (range(1, 3) as $round) {
        $matchups = $engine->generateMatchups($this->session->fresh(), 2, $group);
        expect($matchups)->toHaveCount(2);

        $matchups->each(function (Matchup $matchup, int $i) use ($pairs, $alone, $courts, $group, $round): void {
            expect($pairs)->toContain(pairKey($matchup->teamA), pairKey($matchup->teamB))
                ->and($matchup->allPlayerIds())->not->toContain((int) $alone->id);
            OpenPlayMatch::query()->create([
                'open_play_session_id' => $this->session->id, 'open_play_group_id' => $group?->id, 'court_id' => $courts[$i]->id, 'court_tier' => $i,
                'team_a' => $matchup->teamA, 'team_b' => $matchup->teamB, 'status' => 'completed', 'winner_side' => $round % 2, 'ended_at' => now()->addMinutes($round),
            ]);
        });
    }
})->with(['fair_queue', 'fifo', 'random', 'random_fair', 'winners_stay', 'winners_vs_winners', 'king_of_court', 'round_robin', 'skill_based'])->with([false, true]);

test('winners leave the court after three wins in a row, also with another court running', function (): void {
    $this->session->update(['match_format' => 'winners_stay', 'team_mode' => 'ad_hoc', 'max_consecutive_games' => null]);
    $players = collect(range(1, 8))->map(fn (): OpenPlayParticipant => pairedPlayer());
    $ids = $players->map(fn (OpenPlayParticipant $p): int => (int) $p->id);
    $court = Court::factory()->create(['tenant_id' => $this->session->tenant_id]);
    $won = function (int $minute, array $teamA, array $teamB) use ($court): void {
        OpenPlayMatch::query()->create([
            'open_play_session_id' => $this->session->id, 'court_id' => $court->id, 'team_a' => $teamA, 'team_b' => $teamB,
            'status' => 'completed', 'winner_side' => 0, 'ended_at' => now()->addMinutes($minute),
        ]);
    };
    $stays = fn (): bool => app(MatchmakingEngine::class)->generateMatchups($this->session->fresh(), 1)->first()->courtId === (int) $court->id;
    $winners = [$ids[0], $ids[1]];

    $won(1, $winners, [$ids[2], $ids[3]]);
    $won(3, $winners, [$ids[2], $ids[3]]);
    expect($stays())->toBeTrue();

    $won(4, [$ids[4], $ids[5]], [$ids[6], $ids[7]]);
    $won(5, $winners, [$ids[2], $ids[3]]);
    expect($stays())->toBeFalse();
});

test('pair everyone puts strong with weak, keeps groups apart and leaves the last to join', function (): void {
    $this->session->update(['status' => 'published']);
    [$one, $two] = array_map(fn (int $i): OpenPlayGroup => OpenPlayGroup::query()->create(['open_play_session_id' => $this->session->id, 'name' => "Group {$i}", 'sort_order' => $i]), [1, 2]);
    [$beginner, $pro, $novice, $advanced, $late] = array_map(fn (string $level): OpenPlayParticipant => pairedPlayer($level, ['open_play_group_id' => $one->id]), ['beginner', 'pro', 'novice', 'advanced', 'pro']);
    $others = collect([pairedPlayer(), pairedPlayer()])->each->update(['open_play_group_id' => $two->id]);
    $unplaced = pairedPlayer();

    $this->postJson(pairsUrl('teams/pair-rest'))->assertOk()->assertJsonPath('data', ['made' => 3, 'left' => 2]);

    $pairs = FixedPairs::among($this->session, $this->session->participants()->pluck('id'));
    expect(array_map(pairKey(...), $pairs))->toEqualCanonicalizing([
        pairKey([$beginner->id, $pro->id]), pairKey([$novice->id, $advanced->id]), pairKey($others->pluck('id')->all()),
    ])->and(FixedPairs::withoutPartner($this->session)->pluck('id')->all())->toBe([$late->id, $unplaced->id]);

    $this->postJson(pairsUrl('teams/pair-rest'))->assertOk()->assertJsonPath('data.made', 0);
    $this->postJson(pairsUrl('teams'), ['participant_ids' => [$late->id, $others[0]->id]])->assertUnprocessable();
});

test('only the host can pair everyone', function (): void {
    pairedPlayer();
    pairedPlayer();

    $this->actingAs(User::factory()->create(), 'sanctum')->postJson(pairsUrl('teams/pair-rest'))->assertForbidden();
    expect(OpenPlayTeam::query()->count())->toBe(0);
});

test('partners must be in the same group unless mixing is on', function (): void {
    [$one, $two] = array_map(fn (int $i): OpenPlayGroup => OpenPlayGroup::query()->create(['open_play_session_id' => $this->session->id, 'name' => "Group {$i}", 'sort_order' => $i]), [1, 2]);
    $ids = [pairedPlayer(attributes: ['open_play_group_id' => $one->id])->id, pairedPlayer(attributes: ['open_play_group_id' => $two->id])->id];

    $this->postJson(pairsUrl('teams'), ['participant_ids' => $ids])->assertUnprocessable()->assertJsonValidationErrors('participant_ids');
    $this->session->update(['settings' => ['allow_mixed_skill' => true]]);
    $this->postJson(pairsUrl('teams'), ['participant_ids' => $ids])->assertCreated();
});

test('someone whose partner left can get a new one while the session runs', function (): void {
    [$stays, $leaves, $late] = [pairedPlayer(), pairedPlayer(), pairedPlayer()];
    FixedPairs::make($this->session, $stays->id, $leaves->id);
    $leaves->update(['status' => 'cancelled', 'participant_state' => 'withdrawn']);

    $this->postJson(pairsUrl('teams'), ['participant_ids' => [$stays->id, $late->id]])->assertCreated();

    // The first partner coming back doesn't break up the new pair.
    $leaves->update(['status' => 'registered', 'participant_state' => 'waiting']);
    expect(FixedPairs::among($this->session, [$stays->id, $leaves->id, $late->id]))->toBe([[(int) $stays->id, (int) $late->id]]);
});

test('the host is told how many players need a partner', function (): void {
    pairedPlayer();
    pairedPlayer();
    $this->postJson(pairsUrl('matchmake'))->assertJsonPath('message', '2 players need a partner. Pair them so they can play.');

    $this->session->update(['status' => 'published']);
    expect(collect(StartChecks::of($this->session->fresh()))->firstWhere('key', 'format')['message'])->toStartWith('2 players need a partner.');
});

test('the playoff cut never falls between partners', function (): void {
    $players = collect(range(1, 8))->map(fn (): OpenPlayParticipant => pairedPlayer());
    $pairs = pairOutsideIn($players);
    $this->session->update(['playoff_config' => ['enabled' => true, 'qualify_count' => 4]]);

    $this->postJson(pairsUrl('playoffs/teams'))->assertCreated()->assertJsonCount(2, 'data.teams');

    $teams = OpenPlayTeam::query()->where('is_playoff_team', true)->with('members')->get()
        ->map(fn (OpenPlayTeam $team): string => pairKey($team->members->pluck('open_play_participant_id')->all()));
    expect($pairs->intersect($teams))->toHaveCount(2);

    $ids = OpenPlayTeam::query()->where('is_playoff_team', true)->with('members')->get()->map(fn (OpenPlayTeam $team): int => (int) $team->members[0]->open_play_participant_id)->all();
    $this->postJson(pairsUrl('playoffs/teams/swap'), ['participant_ids' => $ids])->assertUnprocessable()->assertJsonPath('message', 'Fixed partners stay together in the playoffs.');
});

test('the host can swap two players in the draft teams, and the bracket keeps the swap', function (): void {
    $this->session->update(['team_mode' => 'ad_hoc', 'playoff_config' => ['enabled' => true, 'qualify_count' => 4]]);
    collect(range(1, 4))->each(fn () => pairedPlayer());
    $this->postJson(pairsUrl('playoffs/teams'))->assertCreated();
    $draft = fn (): Collection => OpenPlayTeam::query()->where('is_playoff_team', true)->with('members')->orderBy('seed')->get()
        ->map(fn (OpenPlayTeam $team): array => $team->members->sortBy('id')->map(fn ($m): int => (int) $m->open_play_participant_id)->values()->all());
    [[$a, $b], [$c, $d]] = $draft()->all();

    $this->postJson(pairsUrl('playoffs/teams/swap'), ['participant_ids' => [$a, $b]])->assertUnprocessable();
    $this->actingAs(User::factory()->create(), 'sanctum')->postJson(pairsUrl('playoffs/teams/swap'), ['participant_ids' => [$b, $c]])->assertForbidden();
    $this->actingAs($this->host, 'sanctum')->postJson(pairsUrl('playoffs/teams/swap'), ['participant_ids' => [$b, $c]])->assertOk()->assertJsonCount(2, 'data.teams');
    expect($draft()->all())->toBe([[$a, $c], [$b, $d]]);

    $this->postJson(pairsUrl('playoffs/bracket'))->assertCreated();
    expect($draft()->all())->toBe([[$a, $c], [$b, $d]])
        ->and($this->session->fresh()->competitionStage())->toBe(CompetitionStage::Playoffs);
    $this->postJson(pairsUrl('playoffs/teams/swap'), ['participant_ids' => [$b, $c]])->assertUnprocessable();
});

test('the list of pairs says who needs a new partner and leaves out bracket teams', function (): void {
    $players = collect(range(1, 4))->map(fn (): OpenPlayParticipant => pairedPlayer());
    [$first, $second] = [FixedPairs::make($this->session, $players[0]->id, $players[1]->id), FixedPairs::make($this->session, $players[2]->id, $players[3]->id)];
    OpenPlayTeam::query()->create(['open_play_session_id' => $this->session->id, 'name' => 'Bracket team', 'is_playoff_team' => true]);
    $players[3]->update(['status' => 'cancelled']);

    $complete = collect($this->getJson(pairsUrl('teams'))->assertOk()->json('data'))->pluck('complete', 'id')->all();

    expect($complete)->toEqual([(string) $first->id => true, (string) $second->id => false]);
});

test('the list of pairs names each player, and shortens private names for other people', function (): void {
    $this->session->update(['visibility' => 'public']);
    [$open, $private] = [pairedPlayer(), pairedPlayer()];
    $private->user->update(['name' => 'Eli Hidden']);
    $private->user->playerProfile->update(['visibility' => 'private']);
    $guest = pairedPlayer(attributes: ['user_id' => null, 'guest_name' => 'Walk In']);
    $partner = pairedPlayer();
    FixedPairs::make($this->session, $open->id, $private->id);
    FixedPairs::make($this->session, $guest->id, $partner->id);
    $namesFor = fn (User $viewer): array => collect($this->actingAs($viewer, 'sanctum')->getJson(pairsUrl('teams'))->assertOk()->json('data.*.members.*'))
        ->each(fn (array $member) => expect($member['name'])->toBe($member['player']['name']))
        ->pluck('player.name', 'participant_id')->all();

    expect($namesFor($this->host))->toMatchArray([$private->id => 'Eli Hidden', $guest->id => 'Walk In', $open->id => $open->user->name])
        ->and($namesFor($private->user))->toMatchArray([$private->id => 'Eli Hidden'])
        ->and($namesFor(User::factory()->create()))->toMatchArray([$private->id => 'Eli', $open->id => $open->user->name]);
});
