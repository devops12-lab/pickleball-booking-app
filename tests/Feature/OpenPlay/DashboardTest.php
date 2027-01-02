<?php

use App\Models\OpenPlayCourtAllocation;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Services\OpenPlay\CourtAllocator;
use App\Services\OpenPlay\FairnessCalculator;
use App\Services\OpenPlay\MatchLifecycleManager;
use App\Services\OpenPlay\QueueManager;
use App\Support\OpenPlay\DashboardView;
use App\Support\OpenPlay\PublicBoardView;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function makeDashboardView(): DashboardView
{
    return new DashboardView(
        new QueueManager(new FairnessCalculator),
        app(CourtAllocator::class),
        app(MatchLifecycleManager::class),
    );
}

test('dashboard build returns all required keys', function (): void {
    $session = OpenPlaySession::factory()->inProgress()->create();
    $view = makeDashboardView();

    $data = $view->build($session);

    expect($data)->toHaveKeys([
        'session',
        'courts',
        'up_next',
        'queue',
        'standings',
        'recent_matches',
        'timer',
    ]);
});

test('dashboard session summary includes status and participant count', function (): void {
    $session = OpenPlaySession::factory()->inProgress()->create();
    OpenPlayParticipant::factory()->count(4)->waiting()->create([
        'open_play_session_id' => $session->id,
    ]);

    $view = makeDashboardView();
    $data = $view->build($session);

    expect($data['session']['status'])->toBe('in_progress')
        ->and($data['session']['participant_count'])->toBe(4);
});

test('only players with a spot are counted, not the waitlist', function (): void {
    $session = OpenPlaySession::factory()->inProgress()->create(['max_participants' => 4]);
    OpenPlayParticipant::factory()->count(4)->waiting()->create(['open_play_session_id' => $session->id]);
    foreach (['waitlisted', 'requested', 'declined', 'cancelled', 'no_show'] as $status) {
        OpenPlayParticipant::factory()->create(['open_play_session_id' => $session->id, 'status' => $status]);
    }

    expect(makeDashboardView()->build($session->fresh())['session']['participant_count'])->toBe(4)
        ->and(app(PublicBoardView::class)->build($session->fresh())['session']['participant_count'])->toBe(4);
});

test('dashboard queue shows waiting participants ranked by fairness score', function (): void {
    $session = OpenPlaySession::factory()->inProgress()->create();

    $p1 = OpenPlayParticipant::factory()->waiting()->create([
        'open_play_session_id' => $session->id,
        'fairness_score' => 0.5,
    ]);
    $p2 = OpenPlayParticipant::factory()->waiting()->create([
        'open_play_session_id' => $session->id,
        'fairness_score' => 0.9,
    ]);

    $view = makeDashboardView();
    $data = $view->build($session);

    expect($data['queue']['total_waiting'])->toBe(2)
        ->and($data['queue']['participants'][0]['participant_id'])->toBe((string) $p2->id)
        ->and($data['queue']['participants'][1]['participant_id'])->toBe((string) $p1->id);
});

test('dashboard court status includes the match currently on the court', function (): void {
    $session = OpenPlaySession::factory()->inProgress()->create();
    $p1 = OpenPlayParticipant::factory()->waiting()->create(['open_play_session_id' => $session->id]);
    $p2 = OpenPlayParticipant::factory()->waiting()->create(['open_play_session_id' => $session->id]);

    $match = $session->matches()->create([
        'team_a' => [$p1->id],
        'team_b' => [$p2->id],
        'status' => 'in_progress',
        'started_at' => now()->subMinutes(5),
    ]);

    OpenPlayCourtAllocation::factory()->inPlay()->create([
        'open_play_session_id' => $session->id,
        'current_match_id' => $match->id,
    ]);

    $view = makeDashboardView();
    $data = $view->build($session);

    expect($data['courts'])->toHaveCount(1)
        ->and($data['courts'][0]['current_match']['id'])->toBe((string) $match->id)
        ->and($data['courts'][0]['current_match']['game_match_id'])->toBeNull()
        ->and($data['courts'][0]['current_match']['team_a'])->toHaveCount(1)
        ->and($data['courts'][0]['current_match']['team_b'])->toHaveCount(1);
});

test('dashboard up next skips the match already on a court', function (): void {
    $session = OpenPlaySession::factory()->inProgress()->create();
    $players = OpenPlayParticipant::factory()->count(4)->waiting()->create([
        'open_play_session_id' => $session->id,
    ]);

    $onCourt = $session->matches()->create([
        'team_a' => [$players[0]->id],
        'team_b' => [$players[1]->id],
        'status' => 'called',
    ]);

    OpenPlayCourtAllocation::factory()->inPlay()->create([
        'open_play_session_id' => $session->id,
        'current_match_id' => $onCourt->id,
    ]);

    $waiting = $session->matches()->create([
        'team_a' => [$players[2]->id],
        'team_b' => [$players[3]->id],
        'status' => 'generated',
    ]);

    $data = makeDashboardView()->build($session);

    expect(collect($data['up_next'])->pluck('id')->all())->toBe([(string) $waiting->id]);
});

test('dashboard timer shows elapsed and remaining minutes', function (): void {
    $session = OpenPlaySession::factory()->inProgress()->create([
        'starts_at' => now()->subMinutes(30),
        'ends_at' => now()->addMinutes(90),
    ]);

    $view = makeDashboardView();
    $data = $view->build($session);

    expect($data['timer']['elapsed_minutes'])->toBeGreaterThanOrEqual(29)
        ->and($data['timer']['remaining_minutes'])->toBeGreaterThanOrEqual(89);
});

test('dashboard standings computes wins and losses from completed matches', function (): void {
    $session = OpenPlaySession::factory()->inProgress()->create();

    $p1 = OpenPlayParticipant::factory()->waiting()->create([
        'open_play_session_id' => $session->id,
        'games_played' => 2,
    ]);
    $p2 = OpenPlayParticipant::factory()->waiting()->create([
        'open_play_session_id' => $session->id,
        'games_played' => 2,
    ]);

    // Create a completed match where p1 won
    $session->matches()->create([
        'team_a' => [$p1->id],
        'team_b' => [$p2->id],
        'status' => 'completed',
        'winner_side' => 0,
        'score' => '11-5',
        'ended_at' => now(),
    ]);

    $view = makeDashboardView();
    $data = $view->build($session);

    $p1Standing = collect($data['standings'])->firstWhere('participant_id', (string) $p1->id);
    $p2Standing = collect($data['standings'])->firstWhere('participant_id', (string) $p2->id);

    expect($p1Standing['wins'])->toBe(1)
        ->and($p1Standing['losses'])->toBe(0)
        ->and($p2Standing['wins'])->toBe(0)
        ->and($p2Standing['losses'])->toBe(1);
});
