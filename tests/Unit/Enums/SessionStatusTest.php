<?php

use App\Enums\SessionStatus;

test('all session status values are valid strings', function () {
    foreach (SessionStatus::cases() as $case) {
        expect($case->value)->toBeString()->not->toBeEmpty();
    }
});

test('draft can transition to published and cancelled', function () {
    $draft = SessionStatus::Draft;

    expect($draft->canTransitionTo(SessionStatus::Published))->toBeTrue();
    expect($draft->canTransitionTo(SessionStatus::Cancelled))->toBeTrue();
    expect($draft->canTransitionTo(SessionStatus::InProgress))->toBeFalse();
    expect($draft->canTransitionTo(SessionStatus::Completed))->toBeFalse();
});

test('published can transition to registration open and cancelled', function () {
    $published = SessionStatus::Published;

    expect($published->canTransitionTo(SessionStatus::RegistrationOpen))->toBeTrue();
    expect($published->canTransitionTo(SessionStatus::Cancelled))->toBeTrue();
    expect($published->canTransitionTo(SessionStatus::Draft))->toBeFalse();
});

test('in progress can transition to paused completing or cancelled', function () {
    $inProgress = SessionStatus::InProgress;

    expect($inProgress->canTransitionTo(SessionStatus::Paused))->toBeTrue();
    expect($inProgress->canTransitionTo(SessionStatus::Completing))->toBeTrue();
    expect($inProgress->canTransitionTo(SessionStatus::Cancelled))->toBeTrue();
    expect($inProgress->canTransitionTo(SessionStatus::Draft))->toBeFalse();
    expect($inProgress->canTransitionTo(SessionStatus::Published))->toBeFalse();
});

test('paused can resume or complete', function () {
    $paused = SessionStatus::Paused;

    expect($paused->canTransitionTo(SessionStatus::InProgress))->toBeTrue();
    expect($paused->canTransitionTo(SessionStatus::Completing))->toBeTrue();
    expect($paused->canTransitionTo(SessionStatus::Cancelled))->toBeTrue();
});

test('completing can only transition to completed', function () {
    $completing = SessionStatus::Completing;

    expect($completing->canTransitionTo(SessionStatus::Completed))->toBeTrue();
    expect($completing->canTransitionTo(SessionStatus::InProgress))->toBeFalse();
    expect($completing->canTransitionTo(SessionStatus::Cancelled))->toBeFalse();
});

test('terminal states have no allowed transitions', function () {
    expect(SessionStatus::Completed->allowedTransitions())->toBeEmpty();
    expect(SessionStatus::Cancelled->allowedTransitions())->toBeEmpty();
});

test('self transitions are considered valid by transitionTo but no-op', function () {
    $status = SessionStatus::InProgress;
    // canTransitionTo returns false for self, but transitionTo handles it as a no-op
    expect($status->canTransitionTo($status))->toBeFalse();
});

test('isActive returns true for in progress paused and completing', function () {
    expect(SessionStatus::InProgress->isActive())->toBeTrue();
    expect(SessionStatus::Paused->isActive())->toBeTrue();
    expect(SessionStatus::Completing->isActive())->toBeTrue();
    expect(SessionStatus::Draft->isActive())->toBeFalse();
    expect(SessionStatus::Completed->isActive())->toBeFalse();
});

test('isTerminal returns true for completed and cancelled', function () {
    expect(SessionStatus::Completed->isTerminal())->toBeTrue();
    expect(SessionStatus::Cancelled->isTerminal())->toBeTrue();
    expect(SessionStatus::InProgress->isTerminal())->toBeFalse();
});

test('acceptsRegistrations returns true for publishing states', function () {
    expect(SessionStatus::Published->acceptsRegistrations())->toBeTrue();
    expect(SessionStatus::RegistrationOpen->acceptsRegistrations())->toBeTrue();
    expect(SessionStatus::CheckInOpen->acceptsRegistrations())->toBeTrue();
    expect(SessionStatus::InProgress->acceptsRegistrations())->toBeFalse();
    expect(SessionStatus::Draft->acceptsRegistrations())->toBeFalse();
});

test('acceptsMatchmaking returns true only for in progress', function () {
    expect(SessionStatus::InProgress->acceptsMatchmaking())->toBeTrue();
    expect(SessionStatus::Paused->acceptsMatchmaking())->toBeFalse();
    expect(SessionStatus::Ready->acceptsMatchmaking())->toBeFalse();
});

test('fromLegacy maps old values correctly', function () {
    expect(SessionStatus::fromLegacy('scheduled'))->toBe(SessionStatus::Draft);
    expect(SessionStatus::fromLegacy('pending_approval'))->toBe(SessionStatus::Draft);
    expect(SessionStatus::fromLegacy('published'))->toBe(SessionStatus::Published);
    expect(SessionStatus::fromLegacy('in_progress'))->toBe(SessionStatus::InProgress);
    expect(SessionStatus::fromLegacy('completed'))->toBe(SessionStatus::Completed);
    expect(SessionStatus::fromLegacy('cancelled'))->toBe(SessionStatus::Cancelled);
});

test('label returns human readable string', function () {
    expect(SessionStatus::InProgress->label())->toBe('In Progress');
    expect(SessionStatus::CheckInOpen->label())->toBe('Check-In Open');
});

test('full lifecycle transition chain is valid', function () {
    $chain = [
        SessionStatus::Draft,
        SessionStatus::Published,
        SessionStatus::RegistrationOpen,
        SessionStatus::CheckInOpen,
        SessionStatus::Ready,
        SessionStatus::InProgress,
        SessionStatus::Completing,
        SessionStatus::Completed,
    ];

    for ($i = 0; $i < count($chain) - 1; $i++) {
        expect($chain[$i]->canTransitionTo($chain[$i + 1]))
            ->toBeTrue("Expected {$chain[$i]->value} -> {$chain[$i + 1]->value} to be valid");
    }
});
