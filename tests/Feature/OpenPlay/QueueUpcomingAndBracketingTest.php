<?php

use App\Enums\CourtAllocationStatus;
use App\Enums\MatchLifecycleStatus;
use App\Enums\ParticipantState;
use App\Models\OpenPlayCourtAllocation;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Models\User;
use App\Services\Brackets\OpenPlayBracketService;
use App\Services\OpenPlay\AutoPlanner;
use App\Services\OpenPlay\QueueManager;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
});

it('moves a waiting participant up in the ranked queue via move-up endpoint', function (): void {
    $session = OpenPlaySession::factory()->inProgress()->create(['play_mode' => 'singles']);
    $host = User::query()->findOrFail($session->host_id);

    $p1 = OpenPlayParticipant::factory()->waiting()->create([
        'open_play_session_id' => $session->id,
        'queue_since' => now()->subMinutes(10),
        'fairness_score' => 0.8000,
    ]);
    $p2 = OpenPlayParticipant::factory()->waiting()->create([
        'open_play_session_id' => $session->id,
        'queue_since' => now()->subMinutes(5),
        'fairness_score' => 0.5000,
    ]);

    $queueManager = app(QueueManager::class);
    expect($queueManager->rankQueue($session)->pluck('id')->all())->toBe([$p1->id, $p2->id]);

    Sanctum::actingAs($host);
    $this->postJson("/api/v1/open-play/{$session->id}/participants/{$p2->id}/move-up")
        ->assertOk();

    expect($queueManager->rankQueue($session->fresh())->pluck('id')->all())->toBe([$p2->id, $p1->id]);
});

it('assigns manual match immediately to a free court and promotes court-specific Queue Next match when busy court completes', function (): void {
    $session = OpenPlaySession::factory()->inProgress()->create(['play_mode' => 'singles']);
    $host = User::query()->findOrFail($session->host_id);

    $players = OpenPlayParticipant::factory()->count(4)->waiting()->create([
        'open_play_session_id' => $session->id,
    ]);

    Sanctum::actingAs($host);

    // 1. Assign Players to FREE court -> immediately takes the court (called) & sets court_tier = 1
    $first = $this->postJson("/api/v1/open-play/{$session->id}/manual-match", [
        'court_id' => $session->court_id,
        'participant_ids' => [$players[0]->id, $players[1]->id],
    ])->assertCreated();

    $firstMatchId = (int) $first->json('data.match_id');
    $allocation = OpenPlayCourtAllocation::where('open_play_session_id', $session->id)
        ->where('court_id', $session->court_id)
        ->firstOrFail();

    expect((int) $allocation->current_match_id)->toBe($firstMatchId)
        ->and($allocation->status)->toBe(CourtAllocationStatus::InPlay)
        ->and(OpenPlayMatch::findOrFail($firstMatchId)->court_tier)->toBe(1);

    // 2. Queue Next on the SAME BUSY court -> stored as queued upcoming match for that court
    $queued = $this->postJson("/api/v1/open-play/{$session->id}/manual-match", [
        'court_id' => $session->court_id,
        'participant_ids' => [$players[2]->id, $players[3]->id],
    ])->assertCreated();

    $queuedMatchId = (int) $queued->json('data.match_id');
    expect(OpenPlayMatch::findOrFail($queuedMatchId)->queued_next_at)->not->toBeNull();

    // 3. Start and complete the first match -> court-specific Queue Next match promotes automatically!
    $this->postJson("/api/v1/open-play/{$session->id}/matches/{$firstMatchId}/start")->assertOk();
    $this->postJson("/api/v1/open-play/{$session->id}/matches/{$firstMatchId}/complete", [
        'team_a_score' => 11,
        'team_b_score' => 6,
    ])->assertOk();

    expect((int) $allocation->fresh()->current_match_id)->toBe($queuedMatchId)
        ->and(OpenPlayMatch::findOrFail($queuedMatchId)->status)->toBe(MatchLifecycleStatus::Called);
});

it('handles resting/ineligible previous winners safely in winners_stay and king_of_court strategies without crashing', function (): void {
    foreach (['winners_stay', 'winners_vs_winners', 'king_of_court'] as $strategy) {
        $session = OpenPlaySession::factory()->inProgress()->create([
            'play_mode' => 'singles',
            'queue_config' => ['rotation_strategy' => $strategy],
        ]);

        $p1 = OpenPlayParticipant::factory()->resting()->create(['open_play_session_id' => $session->id]);
        $p2 = OpenPlayParticipant::factory()->waiting()->create(['open_play_session_id' => $session->id]);
        $p3 = OpenPlayParticipant::factory()->waiting()->create(['open_play_session_id' => $session->id]);

        // Past completed match where winner (p1) is now resting
        OpenPlayMatch::create([
            'open_play_session_id' => $session->id,
            'court_id' => $session->court_id,
            'court_tier' => 1,
            'team_a' => [$p1->id],
            'team_b' => [$p2->id],
            'score' => '11-4',
            'winner_side' => 0,
            'status' => MatchLifecycleStatus::Completed->value,
            'ended_at' => now()->subMinute(),
            'processed_at' => now()->subMinute(),
        ]);

        $planned = app(AutoPlanner::class)->plan($session);
        expect($planned)->toHaveCount(1);
        expect($planned->first()->allPlayerIds())->toEqualCanonicalizing([$p2->id, $p3->id]);
    }
});

it('prevents OpenPlayBracketService from double-booking called or awaiting_confirmation players and syncs v2 state', function (): void {
    $session = OpenPlaySession::factory()->inProgress()->create([
        'play_mode' => 'singles',
        'match_format' => 'random',
    ]);
    $host = User::query()->findOrFail($session->host_id);

    $p1 = OpenPlayParticipant::factory()->waiting()->create(['open_play_session_id' => $session->id, 'status' => 'checked_in', 'check_in_status' => 'checked_in']);
    $p2 = OpenPlayParticipant::factory()->waiting()->create(['open_play_session_id' => $session->id, 'status' => 'checked_in', 'check_in_status' => 'checked_in']);
    $p3 = OpenPlayParticipant::factory()->waiting()->create(['open_play_session_id' => $session->id, 'status' => 'checked_in', 'check_in_status' => 'checked_in']);
    $p4 = OpenPlayParticipant::factory()->waiting()->create(['open_play_session_id' => $session->id, 'status' => 'checked_in', 'check_in_status' => 'checked_in']);

    // p1 & p2 are already in an awaiting_confirmation match
    OpenPlayMatch::create([
        'open_play_session_id' => $session->id,
        'team_a' => [$p1->id],
        'team_b' => [$p2->id],
        'score' => '11-9',
        'winner_side' => 0,
        'status' => MatchLifecycleStatus::AwaitingConfirmation->value,
    ]);

    app(OpenPlayBracketService::class)->generateMatches($session, $host);

    $generated = OpenPlayMatch::where('open_play_session_id', $session->id)
        ->where('status', 'ready')
        ->firstOrFail();

    expect($generated->allPlayerIds())->toEqualCanonicalizing([$p3->id, $p4->id]);
    expect($p3->fresh()->participant_state)->toBe(ParticipantState::Called);
    expect($p4->fresh()->participant_state)->toBe(ParticipantState::Called);
});
