<?php

/**
 * Scenario F: Player withdrawal during active session.
 */

use App\Enums\ParticipantState;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Services\OpenPlay\FairnessCalculator;
use App\Services\OpenPlay\ParticipantManager;
use App\Services\OpenPlay\QueueManager;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('withdrawing a waiting player removes them from the queue', function (): void {
    $session = OpenPlaySession::factory()->inProgress()->create();
    $participant = OpenPlayParticipant::factory()->waiting()->create([
        'open_play_session_id' => $session->id,
    ]);

    $manager = new ParticipantManager(new QueueManager(new FairnessCalculator));
    $manager->withdraw($participant, $session->host_id);

    expect($participant->fresh()->participant_state)->toBe(ParticipantState::Withdrawn);
});

test('withdrawing a player promotes the next waitlisted participant', function (): void {
    $session = OpenPlaySession::factory()->published()->create([
        'max_participants' => 1,
        'fee' => 0,
    ]);

    $p1 = OpenPlayParticipant::factory()->create(['open_play_session_id' => $session->id]);
    $waitlisted = OpenPlayParticipant::factory()->waitlisted()->create([
        'open_play_session_id' => $session->id,
    ]);

    $manager = new ParticipantManager(new QueueManager(new FairnessCalculator));
    $manager->withdraw($p1, $session->host_id);

    expect($waitlisted->fresh()->participant_state)->toBe(ParticipantState::Registered)
        ->and($waitlisted->fresh()->waitlist_position)->toBeNull();
});

test('marking a player as no-show withdraws them and promotes waitlist', function (): void {
    $session = OpenPlaySession::factory()->inProgress()->create([
        'max_participants' => 2,
    ]);

    $p1 = OpenPlayParticipant::factory()->create(['open_play_session_id' => $session->id]);
    $p2 = OpenPlayParticipant::factory()->create(['open_play_session_id' => $session->id]);
    $waitlisted = OpenPlayParticipant::factory()->waitlisted()->create([
        'open_play_session_id' => $session->id,
    ]);

    $manager = new ParticipantManager(new QueueManager(new FairnessCalculator));
    $manager->markNoShow($p1, $session->host_id);

    expect($p1->fresh()->status)->toBe('no_show')
        ->and($waitlisted->fresh()->participant_state)->toBe(ParticipantState::Registered);
});

test('resting and returning from rest', function (): void {
    $session = OpenPlaySession::factory()->inProgress()->create();
    $participant = OpenPlayParticipant::factory()->waiting()->create([
        'open_play_session_id' => $session->id,
    ]);

    $manager = new ParticipantManager(new QueueManager(new FairnessCalculator));

    $manager->rest($participant, $session->host_id);
    expect($participant->fresh()->participant_state)->toBe(ParticipantState::Resting)
        ->and($participant->fresh()->consecutive_sits)->toBe(1);

    $manager->returnFromRest($participant->fresh(), $session->host_id);
    expect($participant->fresh()->participant_state)->toBe(ParticipantState::Waiting);
});
