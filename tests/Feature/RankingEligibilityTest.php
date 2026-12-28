<?php

use App\Models\GameMatch;
use App\Models\MatchPlayer;
use App\Models\MatchRatingChange;
use App\Models\PlayerProfile;
use App\Models\PlayerStatistic;
use App\Models\User;
use App\Support\Compat\MatchEngine;
use App\Support\Compat\RatingRules;
use Database\Seeders\PlatformAdminSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    Cache::forget('rating_rules');
});

function rankingPlayer(): User
{
    $user = User::factory()->create(['account_status' => 'active']);
    PlayerProfile::create(['user_id' => $user->id, 'display_name' => $user->name, 'visibility' => 'public']);

    return $user;
}

/**
 * Play one finished match. The winner is the first side.
 *
 * @param  list<User>  $winners
 * @param  list<User>  $losers
 */
function finishedMatch(array $winners, array $losers, string $category = 'competitive'): GameMatch
{
    $match = GameMatch::query()->create([
        'match_type' => count($winners) === 1 ? 'singles' : 'doubles',
        'category' => $category,
        'format' => [],
        'status' => 'in_progress',
        'created_by' => $winners[0]->id,
        'scorer_id' => $winners[0]->id,
        'score' => '',
        'first_serving' => 0,
    ]);

    foreach ([$winners, $losers] as $side => $team) {
        foreach ($team as $position => $user) {
            MatchPlayer::query()->create([
                'match_id' => $match->id,
                'user_id' => $user->id,
                'side' => $side,
                'position' => $position,
            ]);
        }
    }

    MatchEngine::completeWithWinner($match, $winners[0]->id, 0, '11-5');

    return $match->fresh();
}

function singlesRecord(User $user): array
{
    $stat = PlayerStatistic::query()->where('user_id', $user->id)->first();

    return [
        'rating' => (int) round((float) ($stat?->singles_rating ?? 1200)),
        'matches' => (int) ($stat?->singles_matches ?? 0),
        'wins' => (int) ($stat?->singles_wins ?? 0),
        'losses' => (int) ($stat?->singles_losses ?? 0),
    ];
}

function singlesBoard(User $viewer): array
{
    // The board is public and reads the signed-in session, as the apps do.
    return test()->actingAs($viewer)
        ->getJson('/api/v1/rankings?type=singles&scope=global')
        ->assertOk()
        ->json('data');
}

test('a player with no rated matches is unranked and left off the board', function (): void {
    $newcomer = rankingPlayer();

    $board = singlesBoard($newcomer);

    expect($board['ranked'])->toBe([])
        ->and($board['provisional'])->toBe([])
        ->and($board['minimum_matches'])->toBe(2)
        ->and($board['me']['rank'])->toBeNull()
        ->and($board['me']['status'])->toBe('unranked');
});

test("a player's first rated match counts but doesn't move their rating", function (): void {
    [$ana, $ben] = [rankingPlayer(), rankingPlayer()];

    $match = finishedMatch([$ana], [$ben]);

    expect(singlesRecord($ana))->toBe(['rating' => 1200, 'matches' => 1, 'wins' => 1, 'losses' => 0])
        ->and(singlesRecord($ben))->toBe(['rating' => 1200, 'matches' => 1, 'wins' => 0, 'losses' => 1]);

    $history = MatchRatingChange::query()->where('match_id', $match->id)->orderBy('player_id')->get();
    expect($history->pluck('change')->all())->toBe([0, 0])
        ->and($history->pluck('result')->all())->toBe(['win', 'loss'])
        ->and($history->pluck('eligible')->all())->toBe([false, false])
        ->and($history->pluck('reason')->unique()->all())->toBe(['qualifying']);

    $board = singlesBoard($ana);
    expect($board['ranked'])->toBe([])
        ->and(collect($board['provisional'])->pluck('player.id')->sort()->values()->all())
        ->toBe(collect([(string) $ana->id, (string) $ben->id])->sort()->values()->all())
        ->and($board['me']['status'])->toBe('provisional')
        ->and($board['me']['rank'])->toBeNull();
});

test('the second rated match moves the rating and ranks the player', function (): void {
    [$ana, $ben] = [rankingPlayer(), rankingPlayer()];

    finishedMatch([$ana], [$ben]);
    $second = finishedMatch([$ana], [$ben]);

    expect(singlesRecord($ana))->toBe(['rating' => 1216, 'matches' => 2, 'wins' => 2, 'losses' => 0])
        ->and(singlesRecord($ben))->toBe(['rating' => 1184, 'matches' => 2, 'wins' => 0, 'losses' => 2])
        ->and(MatchRatingChange::query()->where('match_id', $second->id)->pluck('reason')->unique()->all())
        ->toBe(['rated']);

    $board = singlesBoard($ana);
    expect(collect($board['ranked'])->pluck('player.id')->all())->toBe([(string) $ana->id, (string) $ben->id])
        ->and(collect($board['ranked'])->pluck('rank')->all())->toBe([1, 2])
        ->and($board['provisional'])->toBe([])
        ->and($board['me']['status'])->toBe('ranked');
});

test("a newcomer's first match still moves an established opponent", function (): void {
    [$veteran, $newcomer, $other] = [rankingPlayer(), rankingPlayer(), rankingPlayer()];
    finishedMatch([$veteran], [$other]);
    finishedMatch([$veteran], [$other]);
    $before = singlesRecord($veteran)['rating'];

    finishedMatch([$newcomer], [$veteran]);

    expect(singlesRecord($newcomer)['rating'])->toBe(1200)
        ->and(singlesRecord($veteran)['rating'])->toBeLessThan($before);
});

test('casual matches and the other format never count toward a ranking', function (): void {
    [$ana, $ben, $cara, $dan] = [rankingPlayer(), rankingPlayer(), rankingPlayer(), rankingPlayer()];

    finishedMatch([$ana], [$ben], 'casual');
    finishedMatch([$ana], [$ben], 'casual');
    finishedMatch([$ana, $cara], [$ben, $dan]);
    finishedMatch([$ana, $cara], [$ben, $dan]);

    expect(singlesRecord($ana)['matches'])->toBe(0)
        ->and(singlesBoard($ana)['me']['status'])->toBe('unranked');

    $doubles = $this->actingAs($ana)
        ->getJson('/api/v1/rankings?type=doubles&scope=global')
        ->json('data');
    expect($doubles['me']['status'])->toBe('ranked');
});

test('completing the same match again never rates it twice', function (): void {
    [$ana, $ben] = [rankingPlayer(), rankingPlayer()];
    finishedMatch([$ana], [$ben]);
    $second = finishedMatch([$ana], [$ben]);

    expect(MatchEngine::complete($second, $ana->id))->toBeFalse()
        ->and(MatchEngine::completeWithWinner($second, $ana->id, 1))->toBeFalse()
        ->and(MatchRatingChange::query()->where('match_id', $second->id)->count())->toBe(2)
        ->and(singlesRecord($ana))->toBe(['rating' => 1216, 'matches' => 2, 'wins' => 2, 'losses' => 0]);
});

test('voiding a first match takes the win and the match back out', function (): void {
    [$ana, $ben] = [rankingPlayer(), rankingPlayer()];
    $match = finishedMatch([$ana], [$ben]);

    MatchEngine::reverse($match, $ana->id, 'Entered by mistake');

    expect(singlesRecord($ana))->toBe(['rating' => 1200, 'matches' => 0, 'wins' => 0, 'losses' => 0])
        ->and(singlesRecord($ben))->toBe(['rating' => 1200, 'matches' => 0, 'wins' => 0, 'losses' => 0]);

    $reversal = MatchRatingChange::query()->where('match_id', $match->id)->where('kind', 'reversal')->get();
    expect($reversal)->toHaveCount(2)
        ->and($reversal->pluck('reason')->unique()->all())->toBe(['voided'])
        ->and($reversal->pluck('reversal_of_id')->filter()->count())->toBe(2);
});

test('voiding a rated match restores ratings and makes the player provisional again', function (): void {
    [$ana, $ben] = [rankingPlayer(), rankingPlayer()];
    finishedMatch([$ana], [$ben]);
    $second = finishedMatch([$ana], [$ben]);

    MatchEngine::reverse($second, $ana->id, 'Wrong players');

    expect(singlesRecord($ana))->toBe(['rating' => 1200, 'matches' => 1, 'wins' => 1, 'losses' => 0])
        ->and(singlesBoard($ana)['me']['status'])->toBe('provisional');
});

test("voiding a casual match leaves the players' rated matches alone", function (): void {
    [$ana, $ben] = [rankingPlayer(), rankingPlayer()];
    finishedMatch([$ana], [$ben]);
    $casual = finishedMatch([$ana], [$ben], 'casual');

    MatchEngine::reverse($casual, $ana->id, 'Friendly game');

    expect(singlesRecord($ana))->toBe(['rating' => 1200, 'matches' => 1, 'wins' => 1, 'losses' => 0]);
});

test('player stats show the ranking status and how many matches are left', function (): void {
    [$ana, $ben] = [rankingPlayer(), rankingPlayer()];
    finishedMatch([$ana], [$ben]);

    $singles = $this->withHeaders(apiToken($ana, 'stats'))
        ->getJson("/api/v1/players/{$ana->id}/stats")
        ->assertOk()
        ->json('data.ratings.singles');

    expect($singles)->toMatchArray([
        'status' => 'provisional',
        'provisional' => true,
        'games' => 1,
        'matches_to_rank' => 1,
        'minimum_matches' => 2,
    ]);
});

test('the admin can change the matches needed to be ranked, and older apps can still save', function (): void {
    $this->seed(PlatformAdminSeeder::class);
    $headers = apiToken(createSystemAdmin(), 'rules');
    $rules = ['initial' => 1200, 'provisional_matches' => 5, 'k_provisional' => 32, 'k_established' => 24];

    $this->withHeaders($headers)->putJson('/api/v1/admin/rating-rules', $rules + ['minimum_matches' => 3])
        ->assertOk()
        ->assertJsonPath('data.minimum_matches', 3);

    $this->withHeaders($headers)->putJson('/api/v1/admin/rating-rules', $rules)
        ->assertOk()
        ->assertJsonPath('data.minimum_matches', 3);

    $this->withHeaders($headers)->putJson('/api/v1/admin/rating-rules', $rules + ['minimum_matches' => 0])
        ->assertUnprocessable();
});

test('the older rating list and the offline copy leave out players who are not ranked yet', function (): void {
    [$ana, $ben, $cara] = [rankingPlayer(), rankingPlayer(), rankingPlayer()];
    finishedMatch([$ana], [$ben]);
    finishedMatch([$ana], [$ben]);
    finishedMatch([$cara], [$ben]);

    $listed = collect($this->getJson('/api/v1/public/rankings')->assertOk()->json('data'))
        ->pluck('user_id')->sort()->values()->all();
    expect($listed)->toBe(collect([$ana->id, $ben->id])->sort()->values()->all());

    $offline = collect($this->actingAs($ana, 'sanctum')
        ->getJson('/api/v1/sync/bootstrap?device_id=phone-1&platform=web')
        ->assertOk()
        ->json('data.datasets.rankings'));
    expect($offline->pluck('user_id')->sort()->values()->all())
        ->toBe(collect([(string) $ana->id, (string) $ben->id])->sort()->values()->all())
        ->and($offline->firstWhere('user_id', (string) $ana->id)['wins'])->toBe(2);
});

test('the eligibility report shows who the rule affects and changes nothing', function (): void {
    // Matches rated under the old rule, when the first match already moved ratings.
    RatingRules::save(['minimum_matches' => 1]);
    [$ana, $ben, $cara] = [rankingPlayer(), rankingPlayer(), rankingPlayer()];
    finishedMatch([$ana], [$ben]);
    finishedMatch([$ana], [$ben]);
    finishedMatch([$cara], [$ben]);
    RatingRules::save(['minimum_matches' => 2]);

    $before = [
        PlayerStatistic::query()->orderBy('id')->get()->toArray(),
        MatchRatingChange::query()->orderBy('id')->get()->toArray(),
    ];
    $csv = tempnam(sys_get_temp_dir(), 'ranking-report');

    $this->artisan('rankings:eligibility-report', ['--csv' => $csv])
        ->expectsOutputToContain('Nothing was changed')
        ->assertSuccessful();

    expect([
        PlayerStatistic::query()->orderBy('id')->get()->toArray(),
        MatchRatingChange::query()->orderBy('id')->get()->toArray(),
    ])->toBe($before);

    $rows = collect(array_map('str_getcsv', file($csv, FILE_IGNORE_NEW_LINES)));
    $header = $rows->shift();
    $singles = $rows->map(fn (array $row): array => array_combine($header, $row))
        ->where('format', 'singles')
        ->keyBy('player_id');
    unlink($csv);

    // Ana won twice: +16 under the old rule's first match is replayed as 0.
    expect($singles[$ana->id])->toMatchArray([
        'status' => 'ranked',
        'rated_matches' => '2',
        'rating' => '1231',
        'first_match_change' => '16',
        'replayed_rating' => '1216',
        'difference' => '-15',
    ])
        ->and($singles[$cara->id]['status'])->toBe('provisional')
        ->and($singles[$cara->id]['notes'])->toContain('leaves the official board');
});

test('rules cached by an older release, before the ranking minimum existed, still work after a deploy', function (): void {
    Cache::put('rating_rules', ['initial' => 1200, 'provisional_matches' => 5, 'k_provisional' => 32, 'k_established' => 24], 86400);

    expect(RatingRules::current()['minimum_matches'])->toBe(RatingRules::DEFAULTS['minimum_matches'])
        ->and(RatingRules::status(1))->toBe('provisional');
});
