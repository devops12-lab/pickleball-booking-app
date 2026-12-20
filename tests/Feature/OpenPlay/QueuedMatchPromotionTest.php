<?php

use App\Enums\CourtAllocationStatus;
use App\Enums\MatchLifecycleStatus;
use App\Enums\ParticipantState;
use App\Models\OpenPlayCourtAllocation;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Models\User;
use App\Services\OpenPlay\AutoPlanner;
use App\Services\OpenPlay\MatchLifecycleManager;
use App\Services\OpenPlay\MatchmakingEngine;
use App\Services\OpenPlay\ParticipantManager;
use App\Services\OpenPlay\PostMatchProcessor;
use App\Support\OpenPlay\DashboardView;
use App\Support\OpenPlay\Matchup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/**
 * Queue an upcoming match: four waiting players, no court.
 *
 * @param  list<int>  $participantIds
 */
function queueUpcomingMatch(OpenPlaySession $session, array $participantIds): OpenPlayMatch
{
    return app(MatchmakingEngine::class)->reserveMatchup(
        $session,
        new Matchup(
            teamA: [$participantIds[0], $participantIds[3]],
            teamB: [$participantIds[1], $participantIds[2]],
        ),
        null,
    );
}

/**
 * @return array{0: User, 1: OpenPlaySession}
 */
function runningSessionWithOneCourt(): array
{
    $host = User::factory()->create();
    // The factory session already owns one court, so one match plays at a time.
    $session = OpenPlaySession::factory()->inProgress()->create([
        'host_id' => $host->id,
        'organizer_id' => $host->id,
        'play_mode' => 'doubles',
    ]);

    return [$host, $session];
}

function finishMatch(OpenPlayMatch $match, int $winnerSide, int $actorId): void
{
    app(MatchLifecycleManager::class)->submitQuickResult($match, '11-4', $winnerSide, $actorId);
    app(PostMatchProcessor::class)->process($match->fresh(), $actorId);
}

test('an upcoming match takes the freed court when the playing match ends', function (): void {
    [$host, $session] = runningSessionWithOneCourt();

    $players = OpenPlayParticipant::factory()->count(8)->waiting()->create([
        'open_play_session_id' => $session->id,
    ]);

    $playing = app(AutoPlanner::class)->plan($session)->first();
    expect($playing)->not->toBeNull();

    $waitingIds = OpenPlayParticipant::query()
        ->where('open_play_session_id', $session->id)
        ->where('participant_state', ParticipantState::Waiting->value)
        ->orderBy('id')
        ->pluck('id')
        ->map(fn ($id): int => (int) $id)
        ->all();

    $upcoming = queueUpcomingMatch($session, $waitingIds);

    finishMatch($playing, 0, $host->id);

    $upcoming->refresh();
    $allocation = OpenPlayCourtAllocation::query()
        ->where('open_play_session_id', $session->id)
        ->first();

    expect($upcoming->court_id)->not->toBeNull()
        ->and($upcoming->status)->toBe(MatchLifecycleStatus::Called)
        ->and($allocation->current_match_id)->toBe($upcoming->id)
        ->and($allocation->status)->toBe(CourtAllocationStatus::InPlay)
        ->and(OpenPlayMatch::query()->where('open_play_session_id', $session->id)->count())->toBe(2)
        ->and(OpenPlayParticipant::query()
            ->whereIn('id', $upcoming->allPlayerIds())
            ->where('participant_state', ParticipantState::Called->value)
            ->count())->toBe(4)
        ->and(collect(app(DashboardView::class)->build($session->fresh())['up_next']))->toBeEmpty()
        ->and(OpenPlayParticipant::query()
            ->whereIn('id', $playing->allPlayerIds())
            ->where('participant_state', ParticipantState::Waiting->value)
            ->count())->toBe(4)
        ->and($players)->toHaveCount(8);
});

test('upcoming matches take the court in order until the list is empty, then a new round is built', function (): void {
    [$host, $session] = runningSessionWithOneCourt();

    OpenPlayParticipant::factory()->count(12)->waiting()->create([
        'open_play_session_id' => $session->id,
    ]);

    $playing = app(AutoPlanner::class)->plan($session)->first();

    $queuedIds = OpenPlayParticipant::query()
        ->where('open_play_session_id', $session->id)
        ->where('participant_state', ParticipantState::Waiting->value)
        ->orderBy('id')
        ->pluck('id')
        ->map(fn ($id): int => (int) $id)
        ->all();

    $firstUpcoming = queueUpcomingMatch($session, array_slice($queuedIds, 0, 4));
    $secondUpcoming = queueUpcomingMatch($session, array_slice($queuedIds, 4, 4));

    // Round 1 ends: the first upcoming match replaces it, nothing new is built.
    finishMatch($playing, 0, $host->id);

    expect($firstUpcoming->fresh()->status)->toBe(MatchLifecycleStatus::Called)
        ->and($firstUpcoming->fresh()->court_id)->not->toBeNull()
        ->and($secondUpcoming->fresh()->court_id)->toBeNull()
        ->and(OpenPlayMatch::query()->where('open_play_session_id', $session->id)->count())->toBe(3);

    // Round 2 ends: the second upcoming match replaces it.
    finishMatch($firstUpcoming, 1, $host->id);

    expect($secondUpcoming->fresh()->status)->toBe(MatchLifecycleStatus::Called)
        ->and($secondUpcoming->fresh()->court_id)->not->toBeNull()
        ->and(OpenPlayMatch::query()->where('open_play_session_id', $session->id)->count())->toBe(3);

    // Round 3 ends: the upcoming list is empty, so the next round is generated.
    finishMatch($secondUpcoming, 0, $host->id);

    $matches = OpenPlayMatch::query()->where('open_play_session_id', $session->id)->get();
    $generated = $matches->first(fn (OpenPlayMatch $match): bool => $match->status === MatchLifecycleStatus::Called);

    expect($matches)->toHaveCount(4)
        ->and($generated)->not->toBeNull()
        ->and($generated->court_id)->not->toBeNull();
});

test('a match called while every court is busy goes ahead of the older upcoming matches', function (): void {
    [$host, $session] = runningSessionWithOneCourt();

    OpenPlayParticipant::factory()->count(12)->waiting()->create([
        'open_play_session_id' => $session->id,
    ]);

    $playing = app(AutoPlanner::class)->plan($session)->first();

    $queuedIds = OpenPlayParticipant::query()
        ->where('open_play_session_id', $session->id)
        ->where('participant_state', ParticipantState::Waiting->value)
        ->orderBy('id')
        ->pluck('id')
        ->map(fn ($id): int => (int) $id)
        ->all();

    $olderUpcoming = queueUpcomingMatch($session, array_slice($queuedIds, 0, 4));
    $calledUpcoming = queueUpcomingMatch($session, array_slice($queuedIds, 4, 4));

    Sanctum::actingAs($host);

    $this->postJson("/api/v1/open-play/{$session->id}/matches/{$calledUpcoming->id}/call")
        ->assertOk()
        ->assertJsonPath('data.queued', true);

    finishMatch($playing, 0, $host->id);

    expect($calledUpcoming->fresh()->court_id)->not->toBeNull()
        ->and($calledUpcoming->fresh()->status)->toBe(MatchLifecycleStatus::Called)
        ->and($olderUpcoming->fresh()->court_id)->toBeNull()
        ->and($olderUpcoming->fresh()->status)->toBe(MatchLifecycleStatus::Generated);
});

test('the next round follows the standings of the players', function (): void {
    [$host, $session] = runningSessionWithOneCourt();

    $players = OpenPlayParticipant::factory()->count(8)->waiting()->create([
        'open_play_session_id' => $session->id,
    ]);

    $firstRound = app(AutoPlanner::class)->plan($session)->first();
    $firstRoundIds = $firstRound->allPlayerIds();

    // Team A wins round 1.
    finishMatch($firstRound, 0, $host->id);

    // Nobody plays twice before everyone has played once.
    $secondRound = OpenPlayMatch::query()
        ->where('open_play_session_id', $session->id)
        ->where('status', MatchLifecycleStatus::Called->value)
        ->where('id', '!=', $firstRound->id)
        ->firstOrFail();

    expect(array_intersect($firstRoundIds, $secondRound->allPlayerIds()))->toBe([]);

    // The unused players win round 2, so four players now have one win.
    finishMatch($secondRound, 0, $host->id);

    $winners = array_values(array_filter(
        $players->pluck('id')->map(fn ($id): int => (int) $id)->all(),
        fn (int $id): bool => in_array($id, $firstRoundIds, true) || in_array($id, $secondRound->allPlayerIds(), true),
    ));

    // Round 3 pairs the players with the best record.
    $thirdRound = OpenPlayMatch::query()
        ->where('open_play_session_id', $session->id)
        ->where('status', MatchLifecycleStatus::Called->value)
        ->whereNotIn('id', [$firstRound->id, $secondRound->id])
        ->firstOrFail();

    $expected = array_merge(
        array_slice($firstRoundIds, 0, 2),
        array_slice($secondRound->allPlayerIds(), 0, 2),
    );

    sort($expected);

    expect($thirdRound->allPlayerIds())->toEqualCanonicalizing($expected)
        ->and($winners)->toHaveCount(8);
});

test('an upcoming match with a withdrawn player keeps waiting for a court', function (): void {
    [$host, $session] = runningSessionWithOneCourt();

    OpenPlayParticipant::factory()->count(8)->waiting()->create([
        'open_play_session_id' => $session->id,
    ]);

    $playing = app(AutoPlanner::class)->plan($session)->first();

    $waiting = OpenPlayParticipant::query()
        ->where('open_play_session_id', $session->id)
        ->where('participant_state', ParticipantState::Waiting->value)
        ->orderBy('id')
        ->get();

    $upcoming = queueUpcomingMatch($session, $waiting->pluck('id')->map(fn ($id): int => (int) $id)->all());

    app(ParticipantManager::class)->withdraw($waiting->first(), $host->id);

    finishMatch($playing, 0, $host->id);

    $upcoming->refresh();
    $upNext = collect(app(DashboardView::class)->build($session->fresh())['up_next']);

    expect($upcoming->court_id)->toBeNull()
        ->and($upNext->pluck('id')->all())->toContain((string) $upcoming->id);
});
