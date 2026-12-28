<?php

use App\Models\AppNotification;
use App\Models\Court;
use App\Models\GameMatch;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Models\PlayerProfile;
use App\Models\UmpireAssignment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function umpireAccount(string $name): User
{
    $user = User::factory()->create(['name' => $name, 'account_status' => 'active']);
    PlayerProfile::query()->create(['user_id' => $user->id, 'display_name' => $name, 'skill_level' => 'intermediate']);

    return $user;
}

/**
 * A running singles session on two courts, hosted by a personal organizer.
 */
function runningSession(User $host): OpenPlaySession
{
    $session = OpenPlaySession::factory()->inProgress()->create([
        'organizer_type' => 'personal',
        'organizer_id' => $host->id,
        'host_id' => $host->id,
        'title' => 'Friday Dinks',
        'play_mode' => 'singles',
        'automation_mode' => 'manual',
        'starts_at' => now()->subHour(),
        'ends_at' => now()->addHours(3),
    ]);
    $session->courts()->sync([$session->court_id, Court::factory()->create(['name' => 'Court 2'])->id]);

    return $session;
}

/**
 * An upcoming match with its own two players.
 */
function upcomingMatch(OpenPlaySession $session, int $number): OpenPlayMatch
{
    [$first, $second] = OpenPlayParticipant::factory()->count(2)->checkedIn()->create([
        'open_play_session_id' => $session->id,
        'participant_state' => 'reserved',
    ]);

    return $session->matches()->create([
        'team_a' => [$first->id],
        'team_b' => [$second->id],
        'match_number' => $number,
        'round_number' => 1,
        'status' => 'generated',
    ]);
}

/**
 * @return list<string>
 */
function noticeTypes(User $user): array
{
    return AppNotification::query()->where('user_id', $user->id)->orderBy('created_at')->orderBy('id')->pluck('type')->all();
}

beforeEach(function (): void {
    $this->host = umpireAccount('Hana Host');
    $this->umpire = umpireAccount('Uma Umpire');
    $this->session = runningSession($this->host);
    $this->court = $this->session->court;
    $this->courtTwo = $this->session->courts()->whereKeyNot($this->court->id)->first();
    $this->url = "/api/v1/open-play/{$this->session->id}";
    $this->assign = fn (?User $umpire, array $extra = [], ?Court $court = null) => $this->patchJson(
        "{$this->url}/courts/".($court ?? $this->court)->id.'/scorer',
        ['scoring_mode' => 'live_scorer', 'scorer_user_id' => $umpire?->id] + $extra,
    );
    $this->actingAs($this->host, 'sanctum');
});

test('every match on the court gets the umpire until the session ends', function (): void {
    ($this->assign)($this->umpire)->assertOk();

    foreach ([1, 2, 3] as $number) {
        $match = upcomingMatch($this->session, $number);
        $this->postJson("{$this->url}/matches/{$match->id}/assign-court", ['court_id' => $this->court->id])->assertOk();
        $this->postJson("{$this->url}/matches/{$match->id}/start")->assertOk();
        $this->postJson("{$this->url}/matches/{$match->id}/complete", ['team_a_score' => 11, 'team_b_score' => $number])->assertOk();
    }

    $assignment = UmpireAssignment::query()->sole();

    expect($this->session->matches()->pluck('scorer_user_id')->unique()->all())->toBe([$this->umpire->id])
        ->and($assignment)
        ->status->toBe(UmpireAssignment::STATUS_ACTIVE)
        ->assigned_by->toBe($this->host->id)
        ->event_id->toBe($this->session->id);

    $this->postJson("{$this->url}/complete")->assertOk();

    expect($assignment->fresh())
        ->status->toBe(UmpireAssignment::STATUS_ENDED)
        ->end_reason->toBe(UmpireAssignment::ENDED_COMPLETED)
        ->ended_at->not->toBeNull()
        ->and(noticeTypes($this->umpire))->toContain('umpire_event_ended');
});

test('each match that takes the court sends its own notice', function (): void {
    ($this->assign)($this->umpire)->assertOk();
    $match = upcomingMatch($this->session, 5);

    $this->postJson("{$this->url}/matches/{$match->id}/assign-court", ['court_id' => $this->court->id])->assertOk();
    $this->postJson("{$this->url}/matches/{$match->id}/assign-court", ['court_id' => $this->court->id])->assertOk();

    $notice = AppNotification::query()->where('user_id', $this->umpire->id)->where('type', 'umpire_match_ready')->sole();

    expect($notice)
        ->title->toBe('Your next match is ready')
        ->link->toBe("/open-play/{$this->session->id}/courts/{$this->court->id}/score")
        ->and($notice->body)->toContain('Match 005', $this->court->name, 'Friday Dinks', 'open play', ' vs ');
});

test('assigning the same umpire again changes nothing', function (): void {
    ($this->assign)($this->umpire)->assertOk();
    ($this->assign)($this->umpire)->assertOk();

    expect(UmpireAssignment::query()->count())->toBe(1)
        ->and(noticeTypes($this->umpire))->toBe(['scorer_assigned']);
});

test('replacing an umpire keeps the history and the finished matches', function (): void {
    $second = umpireAccount('Rey Relief');
    ($this->assign)($this->umpire)->assertOk();
    $finished = upcomingMatch($this->session, 1);
    $this->postJson("{$this->url}/matches/{$finished->id}/assign-court", ['court_id' => $this->court->id])->assertOk();
    $this->postJson("{$this->url}/matches/{$finished->id}/start")->assertOk();
    $this->postJson("{$this->url}/matches/{$finished->id}/complete", ['team_a_score' => 11, 'team_b_score' => 4])->assertOk();
    $live = upcomingMatch($this->session, 2);
    $this->postJson("{$this->url}/matches/{$live->id}/assign-court", ['court_id' => $this->court->id])->assertOk();
    $gameId = $this->postJson("{$this->url}/matches/{$live->id}/start")->assertOk()->json('data.game_match_id');

    ($this->assign)($second)->assertOk();

    expect($finished->fresh()->scorer_user_id)->toBe($this->umpire->id)
        ->and($live->fresh()->scorer_user_id)->toBe($second->id)
        ->and((int) GameMatch::query()->find($gameId)->scorer_id)->toBe($second->id)
        ->and(noticeTypes($this->umpire))->toContain('umpire_removed');

    $this->getJson("{$this->url}/umpires")
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.umpire.name', 'Rey Relief')
        ->assertJsonPath('data.0.status', 'active')
        ->assertJsonPath('data.1.umpire.name', 'Uma Umpire')
        ->assertJsonPath('data.1.end_reason', 'replaced');

    $this->actingAs($this->umpire, 'sanctum')
        ->postJson("/api/v1/matches/{$gameId}/submit-result")
        ->assertForbidden();
});

test('a match waiting for the host keeps the umpire who scored it', function (): void {
    ($this->assign)($this->umpire)->assertOk();
    $match = upcomingMatch($this->session, 1);
    $this->postJson("{$this->url}/matches/{$match->id}/assign-court", ['court_id' => $this->court->id])->assertOk();
    $this->postJson("{$this->url}/matches/{$match->id}/start")->assertOk();
    $match->fresh()->update(['status' => 'awaiting_confirmation', 'score' => '11-6', 'winner_side' => 0]);

    ($this->assign)(null)->assertOk();

    expect($match->fresh()->scorer_user_id)->toBe($this->umpire->id)
        ->and(UmpireAssignment::query()->sole()->end_reason)->toBe(UmpireAssignment::ENDED_REMOVED);
});

test('a second court at the same time needs the host to confirm', function (): void {
    ($this->assign)($this->umpire)->assertOk();

    ($this->assign)($this->umpire, court: $this->courtTwo)
        ->assertConflict()
        ->assertJsonPath('message', "Uma Umpire is already the umpire for {$this->court->name} in this event.")
        ->assertJsonStructure(['errors' => ['allow_overlap']]);

    expect(UmpireAssignment::query()->count())->toBe(1);

    ($this->assign)($this->umpire, ['allow_overlap' => true], $this->courtTwo)->assertOk();

    expect(UmpireAssignment::query()->active()->count())->toBe(2);
});

test('an overlap with another host\'s event does not name it', function (int $startsInHours, bool $isBusy): void {
    $other = runningSession(umpireAccount('Other Host'));
    $other->update(['title' => 'Secret Session', 'status' => 'published', 'starts_at' => now()->addHours($startsInHours), 'ends_at' => now()->addHours($startsInHours + 2)]);
    UmpireAssignment::factory()->create(['event_id' => $other->id, 'court_id' => $other->court_id, 'user_id' => $this->umpire->id]);

    $response = ($this->assign)($this->umpire);

    if ($isBusy) {
        $response->assertConflict();
        expect($response->json('message'))->not->toContain('Secret Session');
    } else {
        $response->assertOk();
    }
})->with([
    'overlapping times' => [1, true],
    'a later session' => [5, false],
]);

test('a match that moves goes to the other court\'s umpire', function (): void {
    $second = umpireAccount('Rey Relief');
    ($this->assign)($this->umpire)->assertOk();
    ($this->assign)($second, court: $this->courtTwo)->assertOk();
    $match = upcomingMatch($this->session, 1);
    $this->postJson("{$this->url}/matches/{$match->id}/assign-court", ['court_id' => $this->court->id])->assertOk();

    $this->postJson("{$this->url}/matches/{$match->id}/assign-court", ['court_id' => $this->courtTwo->id])->assertOk();

    expect($match->fresh()->scorer_user_id)->toBe($second->id)
        ->and(noticeTypes($this->umpire))->toContain('umpire_match_moved')
        ->and(noticeTypes($second))->toContain('umpire_match_ready');
});

test('umpires hear about a new session time', function (): void {
    ($this->assign)($this->umpire)->assertOk();

    $this->session->fresh()->update(['starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHours(2)]);

    expect(noticeTypes($this->umpire))->toContain('umpire_rescheduled');
});

test('the umpire is told when a score they recorded is reported', function (): void {
    ($this->assign)($this->umpire)->assertOk();
    $match = upcomingMatch($this->session, 1);
    $this->postJson("{$this->url}/matches/{$match->id}/assign-court", ['court_id' => $this->court->id])->assertOk();
    $this->postJson("{$this->url}/matches/{$match->id}/start")->assertOk();
    $this->postJson("{$this->url}/matches/{$match->id}/complete", ['team_a_score' => 11, 'team_b_score' => 5])->assertOk();
    $player = OpenPlayParticipant::query()->find($match->team_b[0])->user;

    $this->actingAs($player, 'sanctum')
        ->postJson("{$this->url}/matches/{$match->id}/correction-requests", ['team_a_score' => 9, 'team_b_score' => 11])
        ->assertSuccessful();

    expect(noticeTypes($this->umpire))->toContain('umpire_score_questioned');
});

test('cancelling a session ends its assignments', function (): void {
    ($this->assign)($this->umpire)->assertOk();

    $this->postJson("{$this->url}/cancel", ['reason' => 'Heavy rain today'])->assertOk();

    expect(UmpireAssignment::query()->sole())
        ->status->toBe(UmpireAssignment::STATUS_ENDED)
        ->end_reason->toBe(UmpireAssignment::ENDED_CANCELLED);
});

test('the umpire page lists the current, upcoming and finished matches', function (): void {
    ($this->assign)($this->umpire)->assertOk();
    [$done, $live, $waiting] = [upcomingMatch($this->session, 1), upcomingMatch($this->session, 2), upcomingMatch($this->session, 3)];
    $this->postJson("{$this->url}/matches/{$done->id}/assign-court", ['court_id' => $this->court->id])->assertOk();
    $this->postJson("{$this->url}/matches/{$done->id}/start")->assertOk();
    $this->postJson("{$this->url}/matches/{$done->id}/complete", ['team_a_score' => 11, 'team_b_score' => 7])->assertOk();
    $this->postJson("{$this->url}/matches/{$live->id}/assign-court", ['court_id' => $this->court->id])->assertOk();
    $waiting->update(['court_id' => $this->court->id]);

    // On the court but not started: the notice says ready, and so does the page.
    $this->actingAs($this->umpire, 'sanctum')
        ->getJson('/api/v1/umpire/assignments')
        ->assertJsonPath('data.active.0.current.label', 'Match 002')
        ->assertJsonPath('data.active.0.current.state', 'ready')
        ->assertJsonPath('data.active.0.upcoming.0.state', 'waiting');

    $this->actingAs($this->host, 'sanctum');
    $gameId = $this->postJson("{$this->url}/matches/{$live->id}/start")->assertOk()->json('data.game_match_id');

    $this->actingAs($this->umpire, 'sanctum')
        ->getJson('/api/v1/umpire/assignments')
        ->assertOk()
        ->assertJsonCount(1, 'data.active')
        ->assertJsonPath('data.active.0.event_name', 'Friday Dinks')
        ->assertJsonPath('data.active.0.current.label', 'Match 002')
        ->assertJsonPath('data.active.0.current.state', 'live')
        ->assertJsonPath('data.active.0.current.scoring_url', "/matches/{$gameId}?session={$this->session->id}")
        ->assertJsonPath('data.active.0.upcoming.0.label', 'Match 003')
        ->assertJsonPath('data.active.0.completed.0.label', 'Match 001')
        ->assertJsonPath('data.active.0.completed.0.state', 'final');
});

test('people only see their own assignments, and only the host sees the history', function (): void {
    ($this->assign)($this->umpire)->assertOk();
    $stranger = umpireAccount('Sam Stranger');

    $this->actingAs($stranger, 'sanctum')->getJson('/api/v1/umpire/assignments')->assertOk()->assertJsonCount(0, 'data.active');
    $this->getJson("{$this->url}/umpires")->assertForbidden();
    ($this->assign)($stranger)->assertForbidden();
});

test('searching for an umpire does not reveal who owns part of an email', function (): void {
    $this->umpire->update(['email' => 'uma.private@example.test']);

    $this->getJson("{$this->url}/eligible-scorers?search=uma.priv")->assertOk()->assertJsonCount(0, 'data');
    $this->getJson("{$this->url}/eligible-scorers?search=uma.private@example.test")->assertOk()->assertJsonPath('data.0.name', 'Uma Umpire');
});
