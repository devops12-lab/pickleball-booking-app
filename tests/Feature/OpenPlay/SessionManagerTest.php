<?php

use App\Enums\SessionStatus;
use App\Models\OpenPlaySession;
use App\Services\OpenPlay\CourtAllocator;
use App\Services\OpenPlay\FairnessCalculator;
use App\Services\OpenPlay\QueueManager;
use App\Services\OpenPlay\SessionManager;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function makeSessionManager(): SessionManager
{
    return new SessionManager(
        app(CourtAllocator::class),
        new QueueManager(new FairnessCalculator),
    );
}

test('start transitions a ready session to in_progress', function (): void {
    $session = OpenPlaySession::factory()->ready()->create();
    $manager = makeSessionManager();

    $manager->start($session, $session->host_id);

    expect($session->fresh()->status)->toBe(SessionStatus::InProgress);
});

test('start fast-forwards a draft session through intermediate states', function (): void {
    $session = OpenPlaySession::factory()->create(['status' => 'draft']);
    $manager = makeSessionManager();

    $manager->start($session, $session->host_id);

    expect($session->fresh()->status)->toBe(SessionStatus::InProgress);
});

test('start fast-forwards a published session', function (): void {
    $session = OpenPlaySession::factory()->published()->create();
    $manager = makeSessionManager();

    $manager->start($session, $session->host_id);

    expect($session->fresh()->status)->toBe(SessionStatus::InProgress);
});

test('pause transitions an in-progress session to paused', function (): void {
    $session = OpenPlaySession::factory()->inProgress()->create();
    $manager = makeSessionManager();

    $manager->pause($session, $session->host_id);

    expect($session->fresh()->status)->toBe(SessionStatus::Paused);
});

test('resume transitions a paused session back to in_progress', function (): void {
    $session = OpenPlaySession::factory()->create(['status' => 'paused']);
    $manager = makeSessionManager();

    $manager->resume($session, $session->host_id);

    expect($session->fresh()->status)->toBe(SessionStatus::InProgress);
});

test('complete transitions an in-progress session to completed', function (): void {
    $session = OpenPlaySession::factory()->inProgress()->create();
    $manager = makeSessionManager();

    $manager->complete($session, $session->host_id);

    expect($session->fresh()->status)->toBe(SessionStatus::Completed);
});

test('cancel transitions a session to cancelled', function (): void {
    $session = OpenPlaySession::factory()->published()->create();
    $manager = makeSessionManager();

    $manager->cancel($session, $session->host_id, 'Weather');

    expect($session->fresh()->status)->toBe(SessionStatus::Cancelled);
});

test('publish transitions a draft session to published', function (): void {
    $session = OpenPlaySession::factory()->create(['status' => 'draft']);
    $manager = makeSessionManager();

    $manager->publish($session, $session->host_id);

    $fresh = $session->fresh();
    expect($fresh->status)->toBe(SessionStatus::Published)
        ->and($fresh->published_at)->not->toBeNull();
});

test('publish rejects non-draft sessions', function (): void {
    $session = OpenPlaySession::factory()->inProgress()->create();
    $manager = makeSessionManager();

    $manager->publish($session, $session->host_id);
})->throws(RuntimeException::class, 'Only draft sessions can be published.');

test('start rejects a completed session', function (): void {
    $session = OpenPlaySession::factory()->completed()->create();
    $manager = makeSessionManager();

    $manager->start($session, $session->host_id);
})->throws(RuntimeException::class);
