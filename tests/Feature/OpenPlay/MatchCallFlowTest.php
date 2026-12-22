<?php

use App\Enums\CourtAllocationStatus;
use App\Enums\MatchLifecycleStatus;
use App\Models\OpenPlayCourtAllocation;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Models\User;
use App\Services\OpenPlay\CourtAllocator;
use App\Services\OpenPlay\MatchLifecycleManager;
use App\Services\OpenPlay\MatchmakingEngine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

test('calling a generated match moves it to called', function (): void {
    $session = OpenPlaySession::factory()->inProgress()->create();

    $match = $session->matches()->create([
        'team_a' => [],
        'team_b' => [],
        'status' => MatchLifecycleStatus::Generated->value,
        'round_number' => 1,
        'match_number' => 1,
    ]);

    app(MatchmakingEngine::class)->confirmReservation($match);

    expect($match->fresh()->status)->toBe(MatchLifecycleStatus::Called);
});

test('starting a called match moves it and its players to in progress', function (): void {
    $session = OpenPlaySession::factory()->inProgress()->create();
    $scorer = User::factory()->create();

    $p1 = OpenPlayParticipant::factory()->waiting()->create(['open_play_session_id' => $session->id]);
    $p2 = OpenPlayParticipant::factory()->waiting()->create(['open_play_session_id' => $session->id]);

    $match = $session->matches()->create([
        'team_a' => [$p1->id],
        'team_b' => [$p2->id],
        'status' => MatchLifecycleStatus::Generated->value,
        'round_number' => 1,
        'match_number' => 1,
    ]);

    $engine = app(MatchmakingEngine::class);
    $engine->confirmReservation($match);
    $match->refresh();

    $p1->refresh();
    $p2->refresh();

    $gameMatch = app(MatchLifecycleManager::class)->startMatch($match, $scorer);

    $scoringUserIds = $gameMatch->players()->pluck('user_id')->sort()->values()->all();

    expect($match->fresh()->status)->toBe(MatchLifecycleStatus::InProgress)
        ->and($p1->fresh()->participant_state->value)->toBe('playing')
        ->and($p2->fresh()->participant_state->value)->toBe('playing')
        ->and($scoringUserIds)->toBe(collect([$p1->user_id, $p2->user_id])->sort()->values()->all());
});

test('session host can open and score the live scorer for a started match', function (): void {
    $session = OpenPlaySession::factory()->inProgress()->create();
    $host = User::query()->findOrFail($session->host_id);

    $p1 = OpenPlayParticipant::factory()->waiting()->create(['open_play_session_id' => $session->id]);
    $p2 = OpenPlayParticipant::factory()->waiting()->create(['open_play_session_id' => $session->id]);

    $match = $session->matches()->create([
        'team_a' => [$p1->id],
        'team_b' => [$p2->id],
        'status' => MatchLifecycleStatus::Generated->value,
        'round_number' => 1,
        'match_number' => 1,
    ]);

    app(MatchmakingEngine::class)->confirmReservation($match);
    $gameMatch = app(MatchLifecycleManager::class)->startMatch($match->fresh(), $host);

    Sanctum::actingAs($host);

    $this->getJson("/api/v1/matches/{$gameMatch->id}")
        ->assertOk()
        ->assertJsonPath('data.can_score', true);

    $this->postJson("/api/v1/matches/{$gameMatch->id}/score-events", [
        'event_uuid' => 'host-point-1',
        'winner' => 0,
    ])->assertOk()
        ->assertJsonPath('data.state.rallies', 1);
});

test('matchmake creates court allocations when the session has none yet', function (): void {
    $session = OpenPlaySession::factory()->inProgress()->create();
    $host = User::query()->findOrFail($session->host_id);

    OpenPlayParticipant::factory()->count(4)->waiting()->create([
        'open_play_session_id' => $session->id,
    ]);

    Sanctum::actingAs($host);

    $this->postJson("/api/v1/open-play/{$session->id}/matchmake")
        ->assertOk()
        ->assertJsonPath('data.count', 1);

    expect(OpenPlayCourtAllocation::query()
        ->where('open_play_session_id', $session->id)->count())->toBeGreaterThan(0);
});

test('matchmake returns zero matches without an error when no court is free', function (): void {
    $session = OpenPlaySession::factory()->inProgress()->create();
    $host = User::query()->findOrFail($session->host_id);

    OpenPlayParticipant::factory()->count(4)->waiting()->create([
        'open_play_session_id' => $session->id,
    ]);

    OpenPlayCourtAllocation::query()->create([
        'open_play_session_id' => $session->id,
        'court_id' => $session->court_id,
        'status' => CourtAllocationStatus::InPlay->value,
    ]);

    Sanctum::actingAs($host);

    $this->postJson("/api/v1/open-play/{$session->id}/matchmake")
        ->assertOk()
        ->assertJsonPath('data.count', 0);

    expect($session->matches()->count())->toBe(0);
});

test('quick complete awards the match to the chosen side without a score', function (): void {
    $session = OpenPlaySession::factory()->inProgress()->create();
    $host = User::query()->findOrFail($session->host_id);

    $p1 = OpenPlayParticipant::factory()->waiting()->create(['open_play_session_id' => $session->id]);
    $p2 = OpenPlayParticipant::factory()->waiting()->create(['open_play_session_id' => $session->id]);

    $match = $session->matches()->create([
        'team_a' => [$p1->id],
        'team_b' => [$p2->id],
        'status' => MatchLifecycleStatus::Generated->value,
        'round_number' => 1,
        'match_number' => 1,
    ]);

    app(MatchmakingEngine::class)->confirmReservation($match);
    app(MatchLifecycleManager::class)->startMatch($match->fresh(), $host);

    Sanctum::actingAs($host);

    $this->postJson("/api/v1/open-play/{$session->id}/matches/{$match->id}/complete", [
        'winner_side' => 0,
    ])->assertOk()
        ->assertJsonPath('data.score_finalized', true);

    expect($match->fresh()->status)->toBe(MatchLifecycleStatus::Completed)
        ->and($match->fresh()->winner_side)->toBe(0);
});

test('starting a match through the API returns the live scorer id', function (): void {
    $session = OpenPlaySession::factory()->inProgress()->create();
    $host = User::query()->findOrFail($session->host_id);

    $p1 = OpenPlayParticipant::factory()->waiting()->create(['open_play_session_id' => $session->id]);
    $p2 = OpenPlayParticipant::factory()->waiting()->create(['open_play_session_id' => $session->id]);

    $match = $session->matches()->create([
        'team_a' => [$p1->id],
        'team_b' => [$p2->id],
        'status' => MatchLifecycleStatus::Generated->value,
        'round_number' => 1,
        'match_number' => 1,
    ]);

    app(MatchmakingEngine::class)->confirmReservation($match);

    Sanctum::actingAs($host);

    $response = $this->postJson("/api/v1/open-play/{$session->id}/matches/{$match->id}/start")
        ->assertOk()
        ->assertJsonStructure(['data' => ['match_id', 'game_match_id']]);

    $gameMatchId = $response->json('data.game_match_id');
    expect($gameMatchId)->toBeString()->not->toBeEmpty();

    $this->getJson("/api/v1/matches/{$gameMatchId}")
        ->assertOk()
        ->assertJsonPath('data.can_score', true);
});

test('submitting a scorer result moves the open play match, court, and players forward', function (): void {
    $session = OpenPlaySession::factory()->inProgress()->create();
    $host = User::query()->findOrFail($session->host_id);

    $p1 = OpenPlayParticipant::factory()->waiting()->create(['open_play_session_id' => $session->id]);
    $p2 = OpenPlayParticipant::factory()->waiting()->create(['open_play_session_id' => $session->id]);

    $match = $session->matches()->create([
        'team_a' => [$p1->id],
        'team_b' => [$p2->id],
        'status' => MatchLifecycleStatus::Generated->value,
        'round_number' => 1,
        'match_number' => 1,
    ]);

    app(MatchmakingEngine::class)->confirmReservation($match);
    $gameMatch = app(MatchLifecycleManager::class)->startMatch($match->fresh(), $host);

    $allocation = OpenPlayCourtAllocation::factory()->inPlay()->create([
        'open_play_session_id' => $session->id,
        'court_id' => $session->court_id,
        'current_match_id' => $match->id,
    ]);

    Sanctum::actingAs($host);

    $points = 0;
    while ($points < 11) {
        $this->postJson("/api/v1/matches/{$gameMatch->id}/score-events", [
            'event_uuid' => "auto-point-{$points}",
            'winner' => 0,
        ])->assertOk();
        $points++;
    }

    $this->postJson("/api/v1/matches/{$gameMatch->id}/submit-result", [])
        ->assertOk()
        ->assertJsonPath('data.status', 'completed')
        ->assertJsonPath('data.winner', 0);

    // Live Scorer submission stages the Open Play match as awaiting_confirmation until Host records it.
    expect($match->fresh()->status)->toBe(MatchLifecycleStatus::AwaitingConfirmation)
        ->and($match->fresh()->winner_side)->toBe(0);

    $this->postJson("/api/v1/open-play/{$session->id}/matches/{$match->id}/complete")
        ->assertOk()
        ->assertJsonPath('data.winner_side', 0);

    expect($match->fresh()->status)->toBe(MatchLifecycleStatus::Completed)
        ->and($match->fresh()->winner_side)->toBe(0)
        ->and($p1->fresh()->participant_state->value)->toBe('waiting')
        ->and($p2->fresh()->participant_state->value)->toBe('waiting')
        ->and($allocation->fresh()->status)->toBe(CourtAllocationStatus::Available);
});

test('scorer can pick the winner by hand before submitting', function (): void {
    $session = OpenPlaySession::factory()->inProgress()->create();
    $host = User::query()->findOrFail($session->host_id);

    $p1 = OpenPlayParticipant::factory()->waiting()->create(['open_play_session_id' => $session->id]);
    $p2 = OpenPlayParticipant::factory()->waiting()->create(['open_play_session_id' => $session->id]);

    $match = $session->matches()->create([
        'team_a' => [$p1->id],
        'team_b' => [$p2->id],
        'status' => MatchLifecycleStatus::Generated->value,
        'round_number' => 1,
        'match_number' => 1,
    ]);

    app(MatchmakingEngine::class)->confirmReservation($match);
    $gameMatch = app(MatchLifecycleManager::class)->startMatch($match->fresh(), $host);

    Sanctum::actingAs($host);

    $this->postJson("/api/v1/matches/{$gameMatch->id}/submit-result", ['winner' => 0])
        ->assertOk()
        ->assertJsonPath('data.status', 'completed')
        ->assertJsonPath('data.winner', 0);

    expect($match->fresh()->status)->toBe(MatchLifecycleStatus::AwaitingConfirmation)
        ->and($match->fresh()->winner_side)->toBe(0);

    $this->postJson("/api/v1/open-play/{$session->id}/matches/{$match->id}/complete")
        ->assertOk();

    expect($match->fresh()->status)->toBe(MatchLifecycleStatus::Completed)
        ->and($match->fresh()->winner_side)->toBe(0);
});

test('host can plan several upcoming matches and call one onto a free court', function (): void {
    $session = OpenPlaySession::factory()->inProgress()->create(['play_mode' => 'doubles']);
    $host = User::query()->findOrFail($session->host_id);

    $players = OpenPlayParticipant::factory()->count(8)->waiting()->create([
        'open_play_session_id' => $session->id,
    ]);

    Sanctum::actingAs($host);

    $first = $this->postJson("/api/v1/open-play/{$session->id}/manual-match", [
        'participant_ids' => $players->take(4)->pluck('id')->all(),
    ])->assertCreated();

    $second = $this->postJson("/api/v1/open-play/{$session->id}/manual-match", [
        'participant_ids' => $players->slice(4)->pluck('id')->all(),
    ])->assertCreated();

    expect($first->json('data.court_id'))->toBeNull()
        ->and($second->json('data.court_id'))->toBeNull()
        ->and(OpenPlayMatch::query()
            ->where('open_play_session_id', $session->id)
            ->where('status', MatchLifecycleStatus::Generated->value)
            ->whereNull('court_id')
            ->count())->toBe(2);

    $matchId = $first->json('data.match_id');

    $called = $this->postJson("/api/v1/open-play/{$session->id}/matches/{$matchId}/call")
        ->assertOk();

    $match = OpenPlayMatch::query()->findOrFail($matchId);

    expect($match->status)->toBe(MatchLifecycleStatus::Called)
        ->and($match->court_id)->not->toBeNull()
        ->and(OpenPlayCourtAllocation::query()
            ->where('open_play_session_id', $session->id)
            ->where('current_match_id', $match->id)
            ->exists())->toBeTrue()
        // The call announcement names the court, so the API sends it back.
        ->and($called->json('data.court_name'))->toBe($match->court?->name)
        ->and($called->json('data.court_name'))->not->toBeNull();
});

test('calling an upcoming match while every court is busy puts it next in line', function (): void {
    $session = OpenPlaySession::factory()->inProgress()->create(['play_mode' => 'doubles']);
    $host = User::query()->findOrFail($session->host_id);

    $players = OpenPlayParticipant::factory()->count(4)->waiting()->create([
        'open_play_session_id' => $session->id,
    ]);

    Sanctum::actingAs($host);

    $created = $this->postJson("/api/v1/open-play/{$session->id}/manual-match", [
        'participant_ids' => $players->pluck('id')->all(),
    ])->assertCreated();

    $busy = $session->matches()->create([
        'team_a' => [],
        'team_b' => [],
        'status' => MatchLifecycleStatus::InProgress->value,
        'round_number' => 1,
        'match_number' => 99,
    ]);

    app(CourtAllocator::class)->initializeCourts($session);
    $allocation = OpenPlayCourtAllocation::query()
        ->where('open_play_session_id', $session->id)
        ->firstOrFail();
    $allocation->current_match_id = $busy->id;
    $allocation->status = CourtAllocationStatus::InPlay;
    $allocation->save();

    $matchId = $created->json('data.match_id');

    $response = $this->postJson("/api/v1/open-play/{$session->id}/matches/{$matchId}/call")
        ->assertOk()
        ->assertJsonPath('data.queued', true);

    expect($response->json('message'))->toContain('next in line');

    $match = OpenPlayMatch::query()->findOrFail($matchId);

    expect($match->court_id)->toBeNull()
        ->and($match->queued_next_at)->not->toBeNull()
        ->and($match->status)->toBe(MatchLifecycleStatus::Generated);
});
