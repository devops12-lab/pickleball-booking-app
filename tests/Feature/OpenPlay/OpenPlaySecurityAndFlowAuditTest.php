<?php

use App\Enums\MatchLifecycleStatus;
use App\Models\OpenPlayCourtAllocation;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Models\User;
use App\Services\OpenPlay\PostMatchProcessor;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
});

it('blocks cross-session IDOR on nested participant and match endpoints', function (): void {
    $sessionA = OpenPlaySession::factory()->inProgress()->create();
    $sessionB = OpenPlaySession::factory()->inProgress()->create();

    $hostA = User::query()->findOrFail($sessionA->host_id);
    $victimParticipant = OpenPlayParticipant::factory()->waiting()->create([
        'open_play_session_id' => $sessionB->id,
    ]);
    $victimMatch = OpenPlayMatch::create([
        'open_play_session_id' => $sessionB->id,
        'team_a' => [$victimParticipant->id],
        'team_b' => [],
        'status' => MatchLifecycleStatus::Generated->value,
        'round_number' => 1,
        'match_number' => 1,
    ]);

    Sanctum::actingAs($hostA);

    // Host A cannot mutate Session B's participant via Session A's URL
    $this->postJson("/api/v1/open-play/{$sessionA->id}/participants/{$victimParticipant->id}/check-in")
        ->assertNotFound();
    $this->postJson("/api/v1/open-play/{$sessionA->id}/participants/{$victimParticipant->id}/rest")
        ->assertNotFound();
    $this->postJson("/api/v1/open-play/{$sessionA->id}/participants/{$victimParticipant->id}/withdraw")
        ->assertNotFound();

    // Host A cannot mutate Session B's match via Session A's URL
    $this->postJson("/api/v1/open-play/{$sessionA->id}/matches/{$victimMatch->id}/call")
        ->assertNotFound();
    $this->postJson("/api/v1/open-play/{$sessionA->id}/matches/{$victimMatch->id}/start")
        ->assertNotFound();
    $this->postJson("/api/v1/open-play/{$sessionA->id}/matches/{$victimMatch->id}/complete", [
        'team_a_score' => 11,
        'team_b_score' => 5,
    ])->assertNotFound();
    $this->postJson("/api/v1/open-play/{$sessionA->id}/matches/{$victimMatch->id}/cancel")
        ->assertNotFound();
});

it('enforces view authorization on standings and court live-match endpoints for draft sessions', function (): void {
    $draftSession = OpenPlaySession::factory()->create(['status' => 'draft']);
    $outsider = User::factory()->create(['account_status' => 'active']);

    Sanctum::actingAs($outsider);

    $this->getJson("/api/v1/open-play/{$draftSession->id}/standings")
        ->assertForbidden();

    $this->getJson("/api/v1/open-play/{$draftSession->id}/courts/{$draftSession->court_id}/live-match")
        ->assertForbidden();
});

it('processes completed matches even when version was incremented prior to completion, and prevents duplicate processing via processed_at', function (): void {
    $session = OpenPlaySession::factory()->inProgress()->create(['play_mode' => 'singles']);
    $host = User::query()->findOrFail($session->host_id);

    $p1 = OpenPlayParticipant::factory()->playing()->create(['open_play_session_id' => $session->id]);
    $p2 = OpenPlayParticipant::factory()->playing()->create(['open_play_session_id' => $session->id]);

    $match = OpenPlayMatch::create([
        'open_play_session_id' => $session->id,
        'court_id' => $session->court_id,
        'team_a' => [$p1->id],
        'team_b' => [$p2->id],
        'score' => '11-7',
        'winner_side' => 0,
        'status' => MatchLifecycleStatus::Completed->value,
        'version' => 4, // Simulates prior sync/edit bumps before completion
    ]);

    $allocation = OpenPlayCourtAllocation::factory()->inPlay()->create([
        'open_play_session_id' => $session->id,
        'court_id' => $session->court_id,
        'current_match_id' => $match->id,
    ]);

    $processor = app(PostMatchProcessor::class);

    // First run processes despite version === 4 (releases court and auto-plans next match)
    $first = $processor->process($match, (int) $host->id);
    expect($first->scoreFinalized)->toBeTrue()
        ->and($first->courtReleased)->toBeTrue()
        ->and($first->queueUpdated)->toBeTrue()
        ->and($match->fresh()->processed_at)->not->toBeNull()
        ->and($allocation->fresh()->current_match_id)->not->toBe($match->id);

    // Second run is safely idempotent because processed_at is stamped
    $second = $processor->process($match->fresh(), (int) $host->id);
    expect($second->errors)->toContain('Match already processed.');
});
