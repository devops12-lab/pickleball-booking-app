<?php

use App\Enums\CourtAllocationStatus;
use App\Enums\MatchLifecycleStatus;
use App\Enums\SessionStatus;
use App\Models\GameMatch;
use App\Models\OpenPlayCourtAllocation;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->host = User::factory()->create(['account_status' => 'active']);
    $this->session = OpenPlaySession::factory()->inProgress()->create([
        'organizer_type' => 'personal',
        'organizer_id' => $this->host->id,
        'host_id' => $this->host->id,
        'play_mode' => 'singles',
        'automation_mode' => 'manual',
    ]);
    [$first, $second] = OpenPlayParticipant::factory()->count(2)->checkedIn()->create(['open_play_session_id' => $this->session->id]);
    $this->match = $this->session->matches()->create([
        'court_id' => $this->session->court_id,
        'team_a' => [$first->id],
        'team_b' => [$second->id],
        'status' => 'called',
    ]);
    $this->allocation = OpenPlayCourtAllocation::factory()->inPlay()->create([
        'open_play_session_id' => $this->session->id,
        'court_id' => $this->session->court_id,
        'current_match_id' => $this->match->id,
    ]);
    $this->url = "/api/v1/open-play/{$this->session->id}";
    $this->actingAs($this->host, 'sanctum');
});

test('a session cannot end while a match needs a result', function (): void {
    $this->postJson("{$this->url}/matches/{$this->match->id}/start")->assertOk();

    $this->postJson("{$this->url}/complete")
        ->assertConflict()
        ->assertJsonPath('message', '1 match is still being played or waiting for its result. Record its result before you end the session.');

    expect($this->session->fresh()->status)->toBe(SessionStatus::InProgress)
        ->and($this->match->fresh()->status)->toBe(MatchLifecycleStatus::InProgress);
});

test('ending a session cancels matches that never started and frees their courts', function (): void {
    $this->postJson("{$this->url}/complete")->assertOk();

    expect($this->session->fresh()->status)->toBe(SessionStatus::Completed)
        ->and($this->match->fresh()->status)->toBe(MatchLifecycleStatus::Cancelled)
        ->and($this->allocation->fresh())->status->toBe(CourtAllocationStatus::Available)->current_match_id->toBeNull();
});

test('ending a session also closes unfinished playoff matches', function (): void {
    $this->match->update(['stage' => 'playoff']);

    $this->postJson("{$this->url}/complete", ['skip_playoffs' => true])->assertOk();

    expect($this->match->fresh()->status)->toBe(MatchLifecycleStatus::Cancelled);
});

test('cancelling a session stops live matches and frees their courts', function (): void {
    $gameId = $this->postJson("{$this->url}/matches/{$this->match->id}/start")->assertOk()->json('data.game_match_id');

    $this->postJson("{$this->url}/cancel", ['reason' => 'Rain'])->assertOk();

    expect($this->session->fresh()->status)->toBe(SessionStatus::Cancelled)
        ->and(OpenPlayMatch::query()->find($this->match->id)->status->isTerminal())->toBeTrue()
        ->and(GameMatch::query()->find($gameId)->status)->toBe('voided')
        ->and($this->allocation->fresh()->status)->toBe(CourtAllocationStatus::Available);
});
