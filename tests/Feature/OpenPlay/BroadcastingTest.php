<?php

use App\Events\OpenPlay\MatchCompleted;
use App\Events\OpenPlay\MatchGenerated;
use App\Events\OpenPlay\QueueUpdated;
use App\Events\OpenPlay\SessionStateChanged;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Services\OpenPlay\CourtAllocator;
use App\Services\OpenPlay\FairnessCalculator;
use App\Services\OpenPlay\MatchmakingEngine;
use App\Services\OpenPlay\PostMatchProcessor;
use App\Services\OpenPlay\QueueManager;
use App\Services\OpenPlay\SessionManager;
use App\Support\OpenPlay\Matchup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;

uses(RefreshDatabase::class);

test('session state change dispatches SessionStateChanged event', function (): void {
    Event::fake([SessionStateChanged::class]);

    $session = OpenPlaySession::factory()->ready()->create();
    $manager = new SessionManager(
        app(CourtAllocator::class),
        new QueueManager(new FairnessCalculator),
    );

    $manager->start($session, $session->host_id);

    Event::assertDispatched(SessionStateChanged::class, function ($event) use ($session): bool {
        return $event->sessionId === $session->id
            && $event->status === 'in_progress';
    });
});

test('reserving a matchup dispatches MatchGenerated and QueueUpdated events', function (): void {
    Event::fake([MatchGenerated::class, QueueUpdated::class]);

    $session = OpenPlaySession::factory()->inProgress()->create();
    $p1 = OpenPlayParticipant::factory()->waiting()->create(['open_play_session_id' => $session->id]);
    $p2 = OpenPlayParticipant::factory()->waiting()->create(['open_play_session_id' => $session->id]);
    $p3 = OpenPlayParticipant::factory()->waiting()->create(['open_play_session_id' => $session->id]);
    $p4 = OpenPlayParticipant::factory()->waiting()->create(['open_play_session_id' => $session->id]);

    $engine = new MatchmakingEngine(new QueueManager(new FairnessCalculator));

    $matchup = new Matchup(
        teamA: [$p1->id, $p2->id],
        teamB: [$p3->id, $p4->id],
    );

    $engine->reserveMatchup($session, $matchup);

    Event::assertDispatched(MatchGenerated::class, function ($event) use ($session): bool {
        return $event->sessionId === $session->id;
    });

    Event::assertDispatched(QueueUpdated::class, function ($event) use ($session): bool {
        return $event->sessionId === $session->id;
    });
});

test('post-match processing dispatches MatchCompleted event', function (): void {
    Event::fake([MatchCompleted::class, QueueUpdated::class]);

    $session = OpenPlaySession::factory()->inProgress()->create();
    $p1 = OpenPlayParticipant::factory()->playing()->create(['open_play_session_id' => $session->id]);
    $p2 = OpenPlayParticipant::factory()->playing()->create(['open_play_session_id' => $session->id]);

    $match = $session->matches()->create([
        'team_a' => [$p1->id],
        'team_b' => [$p2->id],
        'status' => 'completed',
        'winner_side' => 0,
        'score' => '11-5',
        'version' => 1,
        'round_number' => 1,
        'match_number' => 1,
    ]);

    $processor = new PostMatchProcessor(
        new QueueManager(new FairnessCalculator),
        app(CourtAllocator::class),
        new MatchmakingEngine(new QueueManager(new FairnessCalculator)),
    );

    $processor->process($match, $session->host_id);

    Event::assertDispatched(MatchCompleted::class, function ($event) use ($session, $match): bool {
        return $event->sessionId === $session->id
            && $event->matchId === $match->id
            && $event->winnerSide === 0;
    });
});

test('SessionStateChanged broadcasts on correct channel', function (): void {
    $event = new SessionStateChanged(42, 'in_progress', 'In Progress', 1);

    $channels = $event->broadcastOn();
    expect($channels)->toHaveCount(1)
        ->and($channels[0]->name)->toBe('private-open-play.42');
    expect($event->broadcastAs())->toBe('session.state_changed');
});
