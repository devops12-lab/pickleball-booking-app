<?php

/**
 * Full session lifecycle: Draft → Published → InProgress → Completed.
 */

use App\Enums\ParticipantState;
use App\Enums\SessionStatus;
use App\Models\OpenPlaySession;
use App\Models\User;
use App\Services\OpenPlay\CourtAllocator;
use App\Services\OpenPlay\FairnessCalculator;
use App\Services\OpenPlay\ParticipantManager;
use App\Services\OpenPlay\QueueManager;
use App\Services\OpenPlay\SessionManager;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('full session lifecycle from draft to completed', function (): void {
    $queueManager = new QueueManager(new FairnessCalculator);
    $sessionManager = new SessionManager(app(CourtAllocator::class), $queueManager);
    $participantManager = new ParticipantManager($queueManager);

    // Create a draft session
    $session = OpenPlaySession::factory()->create(['status' => 'draft']);
    $host = $session->host_id;

    // Phase 1: Publish
    $sessionManager->publish($session, $host);
    expect($session->fresh()->status)->toBe(SessionStatus::Published);

    // Phase 2: Register participants
    $players = collect();
    for ($i = 0; $i < 8; $i++) {
        $user = User::factory()->create();
        $players->push($participantManager->register($session->fresh(), $user));
    }
    expect($session->participants()->count())->toBe(8);

    // Phase 3: Open check-in
    $sessionManager->openRegistration($session->fresh(), $host);
    $sessionManager->openCheckIn($session->fresh(), $host);

    // Phase 4: Check in participants
    foreach ($players as $player) {
        $participantManager->checkIn($player->fresh(), $host);
    }
    expect($players->first()->fresh()->participant_state)->toBe(ParticipantState::CheckedIn);

    // Phase 5: Start session (fast-forwards to InProgress)
    $sessionManager->markReady($session->fresh(), $host);
    $sessionManager->start($session->fresh(), $host);
    expect($session->fresh()->status)->toBe(SessionStatus::InProgress);

    // All checked-in participants should be activated to waiting
    $participantManager->activateCheckedInParticipants($session->fresh());
    expect($players->first()->fresh()->participant_state)->toBe(ParticipantState::Waiting);

    // Phase 6: Complete session
    $sessionManager->complete($session->fresh(), $host);
    expect($session->fresh()->status)->toBe(SessionStatus::Completed);
});

test('session cannot be started from completed state', function (): void {
    $manager = new SessionManager(
        app(CourtAllocator::class),
        new QueueManager(new FairnessCalculator),
    );

    $session = OpenPlaySession::factory()->completed()->create();
    $manager->start($session, $session->host_id);
})->throws(RuntimeException::class);

test('session pause and resume cycle', function (): void {
    $manager = new SessionManager(
        app(CourtAllocator::class),
        new QueueManager(new FairnessCalculator),
    );

    $session = OpenPlaySession::factory()->inProgress()->create();
    $host = $session->host_id;

    $manager->pause($session, $host);
    expect($session->fresh()->status)->toBe(SessionStatus::Paused);

    $manager->resume($session->fresh(), $host);
    expect($session->fresh()->status)->toBe(SessionStatus::InProgress);
});
