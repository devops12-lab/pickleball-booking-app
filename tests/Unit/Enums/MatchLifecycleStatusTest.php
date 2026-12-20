<?php

use App\Enums\MatchLifecycleStatus;

test('all match lifecycle status values are valid strings', function () {
    foreach (MatchLifecycleStatus::cases() as $case) {
        expect($case->value)->toBeString()->not->toBeEmpty();
    }
});

test('generated can transition to reserved or cancelled', function () {
    $state = MatchLifecycleStatus::Generated;

    expect($state->canTransitionTo(MatchLifecycleStatus::Reserved))->toBeTrue();
    expect($state->canTransitionTo(MatchLifecycleStatus::Cancelled))->toBeTrue();
    expect($state->canTransitionTo(MatchLifecycleStatus::InProgress))->toBeFalse();
});

test('in progress can transition to paused awaiting confirmation cancelled or voided', function () {
    $state = MatchLifecycleStatus::InProgress;

    expect($state->canTransitionTo(MatchLifecycleStatus::Paused))->toBeTrue();
    expect($state->canTransitionTo(MatchLifecycleStatus::AwaitingConfirmation))->toBeTrue();
    expect($state->canTransitionTo(MatchLifecycleStatus::Cancelled))->toBeTrue();
    expect($state->canTransitionTo(MatchLifecycleStatus::Voided))->toBeTrue();
    expect($state->canTransitionTo(MatchLifecycleStatus::Generated))->toBeFalse();
});

test('awaiting confirmation can complete resume or void', function () {
    $state = MatchLifecycleStatus::AwaitingConfirmation;

    expect($state->canTransitionTo(MatchLifecycleStatus::Completed))->toBeTrue();
    expect($state->canTransitionTo(MatchLifecycleStatus::InProgress))->toBeTrue();
    expect($state->canTransitionTo(MatchLifecycleStatus::Voided))->toBeTrue();
    expect($state->canTransitionTo(MatchLifecycleStatus::Cancelled))->toBeFalse();
});

test('completed can only be voided', function () {
    $state = MatchLifecycleStatus::Completed;

    expect($state->canTransitionTo(MatchLifecycleStatus::Voided))->toBeTrue();
    expect($state->canTransitionTo(MatchLifecycleStatus::InProgress))->toBeFalse();
    expect($state->canTransitionTo(MatchLifecycleStatus::Cancelled))->toBeFalse();
});

test('terminal states except completed have no transitions', function () {
    expect(MatchLifecycleStatus::Cancelled->allowedTransitions())->toBeEmpty();
    expect(MatchLifecycleStatus::Voided->allowedTransitions())->toBeEmpty();
});

test('isActive returns true for in progress and paused', function () {
    expect(MatchLifecycleStatus::InProgress->isActive())->toBeTrue();
    expect(MatchLifecycleStatus::Paused->isActive())->toBeTrue();
    expect(MatchLifecycleStatus::Generated->isActive())->toBeFalse();
    expect(MatchLifecycleStatus::Completed->isActive())->toBeFalse();
});

test('isTerminal returns true for completed cancelled and voided', function () {
    expect(MatchLifecycleStatus::Completed->isTerminal())->toBeTrue();
    expect(MatchLifecycleStatus::Cancelled->isTerminal())->toBeTrue();
    expect(MatchLifecycleStatus::Voided->isTerminal())->toBeTrue();
    expect(MatchLifecycleStatus::InProgress->isTerminal())->toBeFalse();
});

test('isPreStart covers all states before match begins', function () {
    expect(MatchLifecycleStatus::Generated->isPreStart())->toBeTrue();
    expect(MatchLifecycleStatus::Reserved->isPreStart())->toBeTrue();
    expect(MatchLifecycleStatus::Called->isPreStart())->toBeTrue();
    expect(MatchLifecycleStatus::CourtAssigned->isPreStart())->toBeTrue();
    expect(MatchLifecycleStatus::Ready->isPreStart())->toBeTrue();
    expect(MatchLifecycleStatus::InProgress->isPreStart())->toBeFalse();
});

test('acceptsScoring returns true for in progress and paused', function () {
    expect(MatchLifecycleStatus::InProgress->acceptsScoring())->toBeTrue();
    expect(MatchLifecycleStatus::Paused->acceptsScoring())->toBeTrue();
    expect(MatchLifecycleStatus::Ready->acceptsScoring())->toBeFalse();
    expect(MatchLifecycleStatus::Completed->acceptsScoring())->toBeFalse();
});

test('fromLegacy maps old values correctly', function () {
    expect(MatchLifecycleStatus::fromLegacy('scheduled'))->toBe(MatchLifecycleStatus::Generated);
    expect(MatchLifecycleStatus::fromLegacy('ready'))->toBe(MatchLifecycleStatus::Ready);
    expect(MatchLifecycleStatus::fromLegacy('in_progress'))->toBe(MatchLifecycleStatus::InProgress);
    expect(MatchLifecycleStatus::fromLegacy('completed'))->toBe(MatchLifecycleStatus::Completed);
});

test('full match lifecycle transition chain is valid', function () {
    $chain = [
        MatchLifecycleStatus::Generated,
        MatchLifecycleStatus::Reserved,
        MatchLifecycleStatus::Called,
        MatchLifecycleStatus::CourtAssigned,
        MatchLifecycleStatus::Ready,
        MatchLifecycleStatus::InProgress,
        MatchLifecycleStatus::AwaitingConfirmation,
        MatchLifecycleStatus::Completed,
    ];

    for ($i = 0; $i < count($chain) - 1; $i++) {
        expect($chain[$i]->canTransitionTo($chain[$i + 1]))
            ->toBeTrue("Expected {$chain[$i]->value} -> {$chain[$i + 1]->value} to be valid");
    }
});
