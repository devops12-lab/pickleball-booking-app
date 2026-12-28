<?php

use App\Enums\ParticipantState;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Models\User;
use App\Services\OpenPlay\FairnessCalculator;
use App\Services\OpenPlay\ParticipantManager;
use App\Services\OpenPlay\QueueManager;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function makeParticipantManager(): ParticipantManager
{
    return new ParticipantManager(
        new QueueManager(new FairnessCalculator),
    );
}

test('register creates a participant in registered state', function (): void {
    $session = OpenPlaySession::factory()->published()->create(['fee' => 0]);
    $user = User::factory()->create();
    $manager = makeParticipantManager();

    $participant = $manager->register($session, $user);

    expect($participant->participant_state)->toBe(ParticipantState::Registered)
        ->and($participant->user_id)->toBe($user->id)
        ->and($participant->open_play_session_id)->toBe($session->id);
});

test('register creates a waitlisted participant when session is full', function (): void {
    $session = OpenPlaySession::factory()->published()->create([
        'max_participants' => 2,
        'fee' => 0,
    ]);

    // Fill the session
    OpenPlayParticipant::factory()->count(2)->create([
        'open_play_session_id' => $session->id,
    ]);

    $user = User::factory()->create();
    $manager = makeParticipantManager();

    $participant = $manager->register($session, $user);

    expect($participant->participant_state)->toBe(ParticipantState::Waitlisted)
        ->and($participant->waitlist_position)->toBe(1);
});

test('register rejects duplicate registration', function (): void {
    $session = OpenPlaySession::factory()->published()->create(['fee' => 0]);
    $user = User::factory()->create();
    $manager = makeParticipantManager();

    $manager->register($session, $user);
    $manager->register($session, $user);
})->throws(RuntimeException::class, 'This player is already registered for this session.');

test('register rejects when session is not accepting registrations', function (): void {
    $session = OpenPlaySession::factory()->inProgress()->create();
    $user = User::factory()->create();
    $manager = makeParticipantManager();

    $manager->register($session, $user);
})->throws(RuntimeException::class, "Registration isn't open for this session.");

test('check-in transitions participant to checked-in state', function (): void {
    $session = OpenPlaySession::factory()->create(['status' => 'check_in_open']);
    $participant = OpenPlayParticipant::factory()->create([
        'open_play_session_id' => $session->id,
    ]);
    $manager = makeParticipantManager();

    $manager->checkIn($participant, $session->host_id);

    $fresh = $participant->fresh();
    expect($fresh->participant_state)->toBe(ParticipantState::CheckedIn)
        ->and($fresh->checked_in_at)->not->toBeNull();
});

test('check-in auto-enqueues when session is in progress', function (): void {
    $session = OpenPlaySession::factory()->inProgress()->create(['status' => 'in_progress']);
    $participant = OpenPlayParticipant::factory()->create([
        'open_play_session_id' => $session->id,
    ]);
    $manager = makeParticipantManager();

    // Need CheckInOpen or InProgress to accept check-ins
    // InProgress acceptsCheckIn() returns true
    $manager->checkIn($participant, $session->host_id);

    expect($participant->fresh()->participant_state)->toBe(ParticipantState::Waiting);
});

test('withdraw transitions participant to withdrawn', function (): void {
    $session = OpenPlaySession::factory()->inProgress()->create();
    $participant = OpenPlayParticipant::factory()->waiting()->create([
        'open_play_session_id' => $session->id,
    ]);
    $manager = makeParticipantManager();

    $manager->withdraw($participant, $session->host_id);

    expect($participant->fresh()->participant_state)->toBe(ParticipantState::Withdrawn);
});

test('withdraw promotes next waitlisted participant', function (): void {
    $session = OpenPlaySession::factory()->published()->create([
        'max_participants' => 2,
        'fee' => 0,
    ]);

    $p1 = OpenPlayParticipant::factory()->create(['open_play_session_id' => $session->id]);
    $p2 = OpenPlayParticipant::factory()->create(['open_play_session_id' => $session->id]);
    $waitlisted = OpenPlayParticipant::factory()->waitlisted()->create([
        'open_play_session_id' => $session->id,
    ]);

    $manager = makeParticipantManager();
    $manager->withdraw($p1, $session->host_id);

    expect($waitlisted->fresh()->participant_state)->toBe(ParticipantState::Registered)
        ->and($waitlisted->fresh()->waitlist_position)->toBeNull();
});

test('undo check-in returns participant to registered state', function (): void {
    $session = OpenPlaySession::factory()->create(['status' => 'check_in_open']);
    $participant = OpenPlayParticipant::factory()->checkedIn()->create([
        'open_play_session_id' => $session->id,
    ]);
    $manager = makeParticipantManager();

    $manager->undoCheckIn($participant, $session->host_id);

    $fresh = $participant->fresh();
    expect($fresh->participant_state)->toBe(ParticipantState::Registered)
        ->and($fresh->checked_in_at)->toBeNull();
});

test('activate checked-in participants moves them to waiting', function (): void {
    $session = OpenPlaySession::factory()->inProgress()->create();
    $p1 = OpenPlayParticipant::factory()->checkedIn()->create(['open_play_session_id' => $session->id]);
    $p2 = OpenPlayParticipant::factory()->checkedIn()->create(['open_play_session_id' => $session->id]);

    $manager = makeParticipantManager();
    $count = $manager->activateCheckedInParticipants($session);

    expect($count)->toBe(2)
        ->and($p1->fresh()->participant_state)->toBe(ParticipantState::Waiting)
        ->and($p2->fresh()->participant_state)->toBe(ParticipantState::Waiting);
});
