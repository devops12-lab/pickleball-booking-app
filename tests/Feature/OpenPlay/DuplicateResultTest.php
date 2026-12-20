<?php

/**
 * Scenario D: Duplicate match result submission — verifies idempotency.
 */

use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Services\OpenPlay\CourtAllocator;
use App\Services\OpenPlay\FairnessCalculator;
use App\Services\OpenPlay\MatchmakingEngine;
use App\Services\OpenPlay\PostMatchProcessor;
use App\Services\OpenPlay\QueueManager;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('duplicate post-match processing is rejected with idempotency check', function (): void {
    $session = OpenPlaySession::factory()->inProgress()->create();

    $p1 = OpenPlayParticipant::factory()->playing()->create(['open_play_session_id' => $session->id]);
    $p2 = OpenPlayParticipant::factory()->playing()->create(['open_play_session_id' => $session->id]);

    $match = $session->matches()->create([
        'team_a' => [$p1->id],
        'team_b' => [$p2->id],
        'status' => 'completed',
        'winner_side' => 0,
        'score' => '11-7',
        'version' => 1,
        'round_number' => 1,
        'match_number' => 1,
    ]);

    $queueManager = new QueueManager(new FairnessCalculator);
    $processor = new PostMatchProcessor(
        $queueManager,
        app(CourtAllocator::class),
        new MatchmakingEngine($queueManager),
    );

    // First processing should succeed
    $result1 = $processor->process($match, $session->host_id);
    expect($result1->scoreFinalized)->toBeTrue()
        ->and($result1->errors)->not->toContain('Match already processed (version > 1).');

    // Second processing should be rejected (idempotency)
    $result2 = $processor->process($match->fresh(), $session->host_id);
    expect($result2->errors)->toContain('Match already processed (version > 1).');
});

test('post-match processing rejects non-completed match', function (): void {
    $session = OpenPlaySession::factory()->inProgress()->create();

    $match = $session->matches()->create([
        'team_a' => [1],
        'team_b' => [2],
        'status' => 'in_progress',
        'version' => 1,
        'round_number' => 1,
        'match_number' => 1,
    ]);

    $queueManager = new QueueManager(new FairnessCalculator);
    $processor = new PostMatchProcessor(
        $queueManager,
        app(CourtAllocator::class),
        new MatchmakingEngine($queueManager),
    );

    $result = $processor->process($match, $session->host_id);
    expect($result->scoreFinalized)->toBeFalse()
        ->and($result->errors)->toContain('Match is not in completed state.');
});
