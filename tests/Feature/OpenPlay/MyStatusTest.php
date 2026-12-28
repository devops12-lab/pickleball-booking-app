<?php

use App\Models\OpenPlayCourtAllocation;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('a player on court is told which court, without the host console', function (): void {
    $session = OpenPlaySession::factory()->inProgress()->create();
    [$me, $rival] = OpenPlayParticipant::factory()->count(2)->waiting()->create(['open_play_session_id' => $session->id]);
    $match = $session->matches()->create(['team_a' => [$me->id], 'team_b' => [$rival->id], 'status' => 'in_progress', 'started_at' => now()]);
    $court = OpenPlayCourtAllocation::factory()->inPlay()->create(['open_play_session_id' => $session->id, 'current_match_id' => $match->id]);

    $this->actingAs($me->user)->getJson("/api/v1/open-play/{$session->id}/my-status")
        ->assertOk()
        ->assertExactJsonStructure(['success', 'message', 'data' => ['state', 'court_name']])
        ->assertJsonPath('data', ['state' => 'on_court', 'court_name' => $court->court->name]);
    $this->actingAs($me->user)->getJson("/api/v1/open-play/{$session->id}/dashboard")->assertForbidden();
});

test('a player in the queue sees their place, and someone not playing sees nothing', function (): void {
    $session = OpenPlaySession::factory()->inProgress()->create();
    $me = OpenPlayParticipant::factory()->waiting()->create(['open_play_session_id' => $session->id, 'games_played' => 2]);

    $this->actingAs($me->user)->getJson("/api/v1/open-play/{$session->id}/my-status")
        ->assertOk()->assertJsonPath('data.state', 'queued')->assertJsonPath('data.position', 1)->assertJsonPath('data.games_played', 2);
    $this->actingAs(User::factory()->create())->getJson("/api/v1/open-play/{$session->id}/my-status")
        ->assertOk()->assertJsonPath('data', null);
});

test('visitors are asked to sign in', function (): void {
    $session = OpenPlaySession::factory()->inProgress()->create();

    $this->getJson("/api/v1/open-play/{$session->id}/my-status")->assertUnauthorized();
});
