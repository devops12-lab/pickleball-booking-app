<?php

use App\Enums\ParticipantState;

test('all participant state values are valid strings', function () {
    foreach (ParticipantState::cases() as $case) {
        expect($case->value)->toBeString()->not->toBeEmpty();
    }
});

test('registered can transition to waitlisted checked in or withdrawn', function () {
    $state = ParticipantState::Registered;

    expect($state->canTransitionTo(ParticipantState::Waitlisted))->toBeTrue();
    expect($state->canTransitionTo(ParticipantState::CheckedIn))->toBeTrue();
    expect($state->canTransitionTo(ParticipantState::Withdrawn))->toBeTrue();
    expect($state->canTransitionTo(ParticipantState::Playing))->toBeFalse();
});

test('waiting can transition to reserved resting unavailable or withdrawn', function () {
    $state = ParticipantState::Waiting;

    expect($state->canTransitionTo(ParticipantState::Reserved))->toBeTrue();
    expect($state->canTransitionTo(ParticipantState::Resting))->toBeTrue();
    expect($state->canTransitionTo(ParticipantState::Unavailable))->toBeTrue();
    expect($state->canTransitionTo(ParticipantState::Withdrawn))->toBeTrue();
    expect($state->canTransitionTo(ParticipantState::Playing))->toBeFalse();
});

test('reserved can transition to called waiting or withdrawn', function () {
    $state = ParticipantState::Reserved;

    expect($state->canTransitionTo(ParticipantState::Called))->toBeTrue();
    expect($state->canTransitionTo(ParticipantState::Waiting))->toBeTrue();
    expect($state->canTransitionTo(ParticipantState::Withdrawn))->toBeTrue();
    expect($state->canTransitionTo(ParticipantState::Playing))->toBeFalse();
});

test('playing can transition to waiting resting or checked out', function () {
    $state = ParticipantState::Playing;

    expect($state->canTransitionTo(ParticipantState::Waiting))->toBeTrue();
    expect($state->canTransitionTo(ParticipantState::Resting))->toBeTrue();
    expect($state->canTransitionTo(ParticipantState::CheckedOut))->toBeTrue();
    expect($state->canTransitionTo(ParticipantState::Reserved))->toBeFalse();
});

test('checked out has no allowed transitions', function () {
    expect(ParticipantState::CheckedOut->allowedTransitions())->toBeEmpty();
});

test('isQueueEligible is true only for waiting', function () {
    expect(ParticipantState::Waiting->isQueueEligible())->toBeTrue();
    expect(ParticipantState::Resting->isQueueEligible())->toBeFalse();
    expect(ParticipantState::Playing->isQueueEligible())->toBeFalse();
    expect(ParticipantState::Reserved->isQueueEligible())->toBeFalse();
});

test('isInMatchCycle covers reserved through playing', function () {
    expect(ParticipantState::Reserved->isInMatchCycle())->toBeTrue();
    expect(ParticipantState::Called->isInMatchCycle())->toBeTrue();
    expect(ParticipantState::OnCourt->isInMatchCycle())->toBeTrue();
    expect(ParticipantState::Playing->isInMatchCycle())->toBeTrue();
    expect(ParticipantState::Waiting->isInMatchCycle())->toBeFalse();
    expect(ParticipantState::Resting->isInMatchCycle())->toBeFalse();
});

test('isPresent returns true for active session participants', function () {
    expect(ParticipantState::Waiting->isPresent())->toBeTrue();
    expect(ParticipantState::Playing->isPresent())->toBeTrue();
    expect(ParticipantState::Resting->isPresent())->toBeTrue();
    expect(ParticipantState::Registered->isPresent())->toBeFalse();
    expect(ParticipantState::Withdrawn->isPresent())->toBeFalse();
    expect(ParticipantState::CheckedOut->isPresent())->toBeFalse();
});

test('toLegacyQueueState maps correctly', function () {
    expect(ParticipantState::Waiting->toLegacyQueueState())->toBe('waiting');
    expect(ParticipantState::Reserved->toLegacyQueueState())->toBe('waiting');
    expect(ParticipantState::Called->toLegacyQueueState())->toBe('waiting');
    expect(ParticipantState::Playing->toLegacyQueueState())->toBe('playing');
    expect(ParticipantState::OnCourt->toLegacyQueueState())->toBe('playing');
    expect(ParticipantState::Resting->toLegacyQueueState())->toBe('resting');
    expect(ParticipantState::Registered->toLegacyQueueState())->toBeNull();
});

test('toLegacyStatus maps correctly', function () {
    expect(ParticipantState::Registered->toLegacyStatus())->toBe('registered');
    expect(ParticipantState::Waitlisted->toLegacyStatus())->toBe('registered');
    expect(ParticipantState::CheckedIn->toLegacyStatus())->toBe('checked_in');
    expect(ParticipantState::Waiting->toLegacyStatus())->toBe('checked_in');
    expect(ParticipantState::Playing->toLegacyStatus())->toBe('checked_in');
    expect(ParticipantState::Withdrawn->toLegacyStatus())->toBe('cancelled');
    expect(ParticipantState::CheckedOut->toLegacyStatus())->toBe('completed');
});

test('fromLegacy maps old status and queue state to new state', function () {
    expect(ParticipantState::fromLegacy('registered', null))->toBe(ParticipantState::Registered);
    expect(ParticipantState::fromLegacy('checked_in', 'waiting'))->toBe(ParticipantState::Waiting);
    expect(ParticipantState::fromLegacy('checked_in', 'playing'))->toBe(ParticipantState::Playing);
    expect(ParticipantState::fromLegacy('checked_in', 'resting'))->toBe(ParticipantState::Resting);
    expect(ParticipantState::fromLegacy('cancelled', null))->toBe(ParticipantState::Withdrawn);
    expect(ParticipantState::fromLegacy('no_show', null))->toBe(ParticipantState::Withdrawn);
    expect(ParticipantState::fromLegacy('completed', null))->toBe(ParticipantState::CheckedOut);
    expect(ParticipantState::fromLegacy('checked_in', null))->toBe(ParticipantState::CheckedIn);
});

test('full match cycle transition chain is valid', function () {
    $chain = [
        ParticipantState::Registered,
        ParticipantState::CheckedIn,
        ParticipantState::Waiting,
        ParticipantState::Reserved,
        ParticipantState::Called,
        ParticipantState::OnCourt,
        ParticipantState::Playing,
        ParticipantState::Waiting, // back to queue after match
    ];

    for ($i = 0; $i < count($chain) - 1; $i++) {
        expect($chain[$i]->canTransitionTo($chain[$i + 1]))
            ->toBeTrue("Expected {$chain[$i]->value} -> {$chain[$i + 1]->value} to be valid");
    }
});
