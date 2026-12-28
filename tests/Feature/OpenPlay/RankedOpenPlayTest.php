<?php

use App\Models\Court;
use App\Models\GameMatch;
use App\Models\MatchRatingChange;
use App\Models\OpenPlayCourtAllocation;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Models\PlayerStatistic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;

uses(RefreshDatabase::class);

beforeEach(fn () => Cache::forget('rating_rules'));

/**
 * A singles open play session between the same two players.
 *
 * @return array{session: OpenPlaySession, host: User, first: OpenPlayParticipant, second: OpenPlayParticipant}
 */
function rankedSession(bool $ranked): array
{
    $host = User::factory()->create(['account_status' => 'active']);
    $session = OpenPlaySession::factory()->inProgress()->create([
        'organizer_type' => 'personal',
        'organizer_id' => $host->id,
        'host_id' => $host->id,
        'play_mode' => 'singles',
        'automation_mode' => 'manual',
        'is_ranked' => $ranked,
    ]);
    [$first, $second] = OpenPlayParticipant::factory()->count(2)->checkedIn()->create(['open_play_session_id' => $session->id]);

    return ['session' => $session, 'host' => $host, 'first' => $first, 'second' => $second];
}

/**
 * The host starts a match and records the first side as the winner.
 *
 * @param  array{session: OpenPlaySession, host: User, first: OpenPlayParticipant, second: OpenPlayParticipant}  $setup
 */
function hostRecords(object $test, array $setup, string $scoringMode = 'manual'): OpenPlayMatch
{
    $session = $setup['session'];
    $match = $session->matches()->create([
        'court_id' => $session->court_id,
        'team_a' => [$setup['first']->id],
        'team_b' => [$setup['second']->id],
        'status' => 'generated',
        'scoring_mode' => $scoringMode,
    ]);
    OpenPlayCourtAllocation::query()->where('court_id', $session->court_id)->delete();
    OpenPlayCourtAllocation::factory()->inPlay()->create([
        'open_play_session_id' => $session->id,
        'court_id' => $session->court_id,
        'current_match_id' => $match->id,
        'scoring_mode' => $scoringMode,
    ]);
    $url = "/api/v1/open-play/{$session->id}/matches/{$match->id}";
    $test->actingAs($setup['host'], 'sanctum')->postJson("{$url}/start")->assertOk();
    $test->postJson("{$url}/complete", ['team_a_score' => 11, 'team_b_score' => 5])->assertOk();

    return $match->fresh();
}

function singlesOf(User $user): array
{
    $stat = PlayerStatistic::query()->where('user_id', $user->id)->first();

    return [
        'rating' => (int) round((float) ($stat?->singles_rating ?? 1200)),
        'matches' => (int) ($stat?->singles_matches ?? 0),
        'wins' => (int) ($stat?->singles_wins ?? 0),
        'losses' => (int) ($stat?->singles_losses ?? 0),
    ];
}

test('a result in an unranked session never touches rankings', function (string $scoringMode): void {
    $setup = rankedSession(false);

    hostRecords($this, $setup);
    hostRecords($this, $setup, $scoringMode);

    expect(MatchRatingChange::query()->count())->toBe(0)
        ->and(singlesOf($setup['first']->user)['matches'])->toBe(0);
})->with(['manual', 'live_scorer']);

test("a ranked session's results count once the host records them", function (string $scoringMode): void {
    $setup = rankedSession(true);
    [$winner, $loser] = [$setup['first']->user, $setup['second']->user];

    $first = hostRecords($this, $setup, $scoringMode);

    expect(GameMatch::query()->find($first->match_id)->category)->toBe('competitive')
        ->and(singlesOf($winner))->toBe(['rating' => 1200, 'matches' => 1, 'wins' => 1, 'losses' => 0])
        ->and(singlesOf($loser))->toBe(['rating' => 1200, 'matches' => 1, 'wins' => 0, 'losses' => 1]);

    hostRecords($this, $setup, $scoringMode);

    expect(singlesOf($winner))->toBe(['rating' => 1216, 'matches' => 2, 'wins' => 2, 'losses' => 0])
        ->and(singlesOf($loser))->toBe(['rating' => 1184, 'matches' => 2, 'wins' => 0, 'losses' => 2]);
})->with(['manual', 'live_scorer']);

test('recording the same ranked result again changes nothing', function (): void {
    $setup = rankedSession(true);
    $match = hostRecords($this, $setup);
    $url = "/api/v1/open-play/{$setup['session']->id}/matches/{$match->id}";

    $this->postJson("{$url}/complete", ['team_a_score' => 11, 'team_b_score' => 5])->assertOk();

    expect(MatchRatingChange::query()->where('match_id', $match->match_id)->count())->toBe(2)
        ->and(singlesOf($setup['first']->user)['matches'])->toBe(1);
});

test('correcting the winner of a ranked result recalculates it from the earlier ratings', function (): void {
    $setup = rankedSession(true);
    [$a, $b] = [$setup['first']->user, $setup['second']->user];
    hostRecords($this, $setup);
    $second = hostRecords($this, $setup);

    $url = "/api/v1/open-play/{$setup['session']->id}/matches/{$second->id}";
    $this->postJson("{$url}/corrections", ['team_a_score' => 5, 'team_b_score' => 11, 'reason' => 'Sides were swapped'])
        ->assertOk();

    // Both were on 1200 before the second match, so the corrected result is a
    // straight swap.
    expect(singlesOf($a))->toBe(['rating' => 1184, 'matches' => 2, 'wins' => 1, 'losses' => 1])
        ->and(singlesOf($b))->toBe(['rating' => 1216, 'matches' => 2, 'wins' => 1, 'losses' => 1]);

    $rows = MatchRatingChange::query()->where('match_id', $second->match_id)->orderBy('id')->get();
    expect($rows->map(fn ($row) => [$row->kind, $row->revision, $row->change])->all())->toBe([
        ['match', 0, 16], ['match', 0, -16],
        ['reversal', 0, -16], ['reversal', 0, 16],
        ['match', 1, -16], ['match', 1, 16],
    ])->and($rows->where('kind', 'reversal')->pluck('reason')->unique()->all())->toBe(['corrected']);

    // Correcting back restores the first result through another revision.
    $this->postJson("{$url}/corrections", ['team_a_score' => 11, 'team_b_score' => 5])->assertOk();

    expect(singlesOf($a))->toBe(['rating' => 1216, 'matches' => 2, 'wins' => 2, 'losses' => 0])
        ->and(MatchRatingChange::query()->where('match_id', $second->match_id)->max('revision'))->toBe(2);
});

test('a session cannot switch rankings on or off once it has results', function (): void {
    $setup = rankedSession(false);
    $setup['host']->forceFill(['organizer_status' => 'approved'])->save();
    // Sessions made through the app list their courts, at the session's venue.
    Court::query()->whereKey($setup['session']->court_id)->update(['tenant_id' => $setup['session']->tenant_id]);
    $setup['session']->courts()->syncWithoutDetaching([$setup['session']->court_id]);
    $this->actingAs($setup['host'], 'sanctum');

    $this->patchJson("/api/v1/open-play/{$setup['session']->id}", ['is_ranked' => true])
        ->assertOk()
        ->assertJsonPath('data.is_ranked', true);

    hostRecords($this, $setup);

    $this->patchJson("/api/v1/open-play/{$setup['session']->id}", ['is_ranked' => false])
        ->assertUnprocessable()
        ->assertJsonPath('errors.is_ranked.0', "This session already has results, so whether it counts toward rankings can't change.");

    expect($setup['session']->fresh()->is_ranked)->toBeTrue();
});

test('a match stopped by cancelling a ranked session never counts', function (): void {
    $setup = rankedSession(true);
    hostRecords($this, $setup);
    $session = $setup['session'];
    $live = $session->matches()->create([
        'court_id' => $session->court_id,
        'team_a' => [$setup['first']->id],
        'team_b' => [$setup['second']->id],
        'status' => 'generated',
        'scoring_mode' => 'manual',
    ]);
    OpenPlayCourtAllocation::query()->where('court_id', $session->court_id)->delete();
    OpenPlayCourtAllocation::factory()->inPlay()->create([
        'open_play_session_id' => $session->id,
        'court_id' => $session->court_id,
        'current_match_id' => $live->id,
        'scoring_mode' => 'manual',
    ]);
    $url = "/api/v1/open-play/{$session->id}";
    $this->actingAs($setup['host'], 'sanctum')->postJson("{$url}/matches/{$live->id}/start")->assertOk();
    $before = [singlesOf($setup['first']->user), singlesOf($setup['second']->user)];

    $this->postJson("{$url}/cancel", ['reason' => 'Rain'])->assertOk();

    expect([singlesOf($setup['first']->user), singlesOf($setup['second']->user)])->toBe($before)
        ->and($before[0]['matches'])->toBe(1)
        ->and(MatchRatingChange::query()->where('match_id', $live->fresh()->match_id)->count())->toBe(0);
});
