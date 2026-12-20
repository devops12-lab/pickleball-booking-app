<?php

/**
 * Scenario A: 7 players, 1 court — verifies fairness-based rotation.
 *
 * With 7 players and 1 court:
 * - 4 players can play at a time (doubles)
 * - 3 players wait in queue
 * - After each match, players rotate back through the queue
 * - Fairness scoring ensures even play distribution
 */

use App\Enums\ParticipantState;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Services\OpenPlay\FairnessCalculator;
use App\Services\OpenPlay\MatchmakingEngine;
use App\Services\OpenPlay\QueueManager;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('7 players 1 court generates valid matchup leaving 3 waiting', function (): void {
    $session = OpenPlaySession::factory()->inProgress()->create([
        'play_mode' => 'doubles',
    ]);

    // Create 7 waiting participants
    $participants = OpenPlayParticipant::factory()
        ->count(7)
        ->waiting()
        ->create(['open_play_session_id' => $session->id]);

    $queueManager = new QueueManager(new FairnessCalculator);
    $engine = new MatchmakingEngine($queueManager);

    // Generate matchup for 1 court
    $matchups = $engine->generateMatchups($session, 1);

    expect($matchups)->toHaveCount(1);

    $matchup = $matchups->first();
    expect($matchup->teamA)->toHaveCount(2)
        ->and($matchup->teamB)->toHaveCount(2);

    // All 4 selected players should be unique
    $allPlayers = array_merge($matchup->teamA, $matchup->teamB);
    expect(array_unique($allPlayers))->toHaveCount(4);

    // Reserve the matchup
    $match = $engine->reserveMatchup($session, $matchup);

    // 4 players should be reserved, 3 still waiting
    $waitingCount = $queueManager->waitingCount($session);
    expect($waitingCount)->toBe(3);

    $reservedCount = $session->participants()
        ->where('participant_state', ParticipantState::Reserved->value)
        ->count();
    expect($reservedCount)->toBe(4);
});

test('after requeue, previously playing players return to queue with updated scores', function (): void {
    $session = OpenPlaySession::factory()->inProgress()->create([
        'play_mode' => 'doubles',
    ]);

    $participants = OpenPlayParticipant::factory()
        ->count(4)
        ->playing()
        ->create([
            'open_play_session_id' => $session->id,
            'games_played' => 1,
        ]);

    $queueManager = new QueueManager(new FairnessCalculator);

    $pairCounts = $queueManager->getPairCounts($session, $participants->pluck('id')->all());
    $queueManager->requeue($participants, $pairCounts['partners'], $pairCounts['opponents']);

    foreach ($participants as $p) {
        $fresh = $p->fresh();
        expect($fresh->participant_state)->toBe(ParticipantState::Waiting)
            ->and($fresh->games_played)->toBe(2)
            ->and($fresh->queue_since)->not->toBeNull();
    }
});
