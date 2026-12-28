<?php

use App\Models\AppNotification;
use App\Models\AuditLog;
use App\Models\Court;
use App\Models\EventReport;
use App\Models\MatchResultSubmission;
use App\Models\OfflineEventHold;
use App\Models\OpenPlayCourtAllocation;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Models\PlayerProfile;
use App\Models\SyncConflict;
use App\Models\Tournament;
use App\Models\TournamentParticipant;
use App\Models\User;
use App\Support\EventVisibility;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function reportPlayer(string $name, string $visibility = 'public'): User
{
    $user = User::factory()->create(['name' => $name, 'account_status' => 'active']);
    PlayerProfile::query()->updateOrCreate(['user_id' => $user->id], ['display_name' => $name, 'visibility' => $visibility]);

    return $user;
}

/**
 * A singles session with one match, called to its court.
 *
 * @return array{session: OpenPlaySession, match: OpenPlayMatch, host: User, ana: User, ben: User, url: string, report: string}
 */
function sessionWithMatch(object $test): array
{
    [$host, $ana, $ben] = [reportPlayer('Host One'), reportPlayer('Ana Cruz'), reportPlayer('Ben Reyes', 'private')];
    $session = OpenPlaySession::factory()->inProgress()->create([
        'organizer_type' => 'personal', 'organizer_id' => $host->id, 'host_id' => $host->id,
        'title' => 'Friday dinks', 'play_mode' => 'singles', 'automation_mode' => 'manual', 'fee' => 0,
        'court_id' => Court::factory()->create(['name' => 'Court 1'])->id,
    ]);
    $rows = collect([$ana, $ben])->map(fn (User $user) => OpenPlayParticipant::factory()->checkedIn()->create(['open_play_session_id' => $session->id, 'user_id' => $user->id]));
    $match = $session->matches()->create([
        'court_id' => $session->court_id, 'round_number' => 1, 'match_number' => 1,
        'team_a' => [$rows[0]->id], 'team_b' => [$rows[1]->id], 'status' => 'generated',
    ]);
    $session->courts()->sync([$session->court_id]);
    OpenPlayCourtAllocation::factory()->inPlay()->create(['open_play_session_id' => $session->id, 'court_id' => $session->court_id, 'current_match_id' => $match->id]);
    $test->actingAs($host, 'sanctum');

    return [
        'session' => $session, 'match' => $match, 'host' => $host, 'ana' => $ana, 'ben' => $ben,
        'url' => "/api/v1/open-play/{$session->id}",
        'report' => "/api/v1/events/open_play/{$session->id}/report",
    ];
}

/** Play the match 11-5 for Ana and end the session. */
function finishedSession(object $test): array
{
    $made = sessionWithMatch($test);
    $test->postJson("{$made['url']}/matches/{$made['match']->id}/start")->assertOk();
    $test->travel(20)->minutes();
    $test->postJson("{$made['url']}/matches/{$made['match']->id}/complete", ['team_a_score' => 11, 'team_b_score' => 5])->assertOk();
    $test->postJson("{$made['url']}/complete")->assertOk();

    return $made;
}

it('builds the final report when a session ends', function (): void {
    ['report' => $report, 'ana' => $ana, 'ben' => $ben, 'session' => $session, 'match' => $match] = finishedSession($this);

    $data = $this->getJson($report)->assertOk()
        ->assertJsonPath('data.version', 1)
        ->assertJsonPath('data.corrected_at', null)
        ->assertJsonPath('data.summary.participants', 2)
        ->assertJsonPath('data.summary.matches', 1)
        ->assertJsonPath('data.summary.rounds', 1)
        ->assertJsonPath('data.summary.duration_minutes', 20)
        ->assertJsonPath('data.courts.0.name', 'Court 1')
        ->assertJsonPath('data.courts.0.minutes', 20)
        ->assertJsonPath('data.matches.0.score', '11-5')
        ->assertJsonPath('data.matches.0.winner_side', 0)
        ->assertJsonPath('data.player_stats.0.wins', 1)
        ->assertJsonPath('data.player_stats.0.point_diff', 6)
        ->json('data');

    expect($data['people'][$data['winners'][0]['ids'][0]]['name'])->toBe('Ana Cruz');

    foreach ([$ana, $ben] as $player) {
        $types = AppNotification::query()->where('user_id', $player->id)->pluck('type');
        expect($types->filter(fn (string $type): bool => $type === 'event_completed')->count())->toBe(1)
            ->and($types->filter(fn (string $type): bool => $type === 'open_play_result')->count())->toBe(1);
    }

    expect(AppNotification::query()->where('type', 'open_play_result')->first()->about)->toBe([
        'event_type' => 'open_play',
        'event_id' => (string) $session->id,
        'match_id' => (string) $match->id,
        'court_id' => (string) $match->court_id,
    ]);
});

it('keeps limited profiles and money out of what a visitor reads', function (): void {
    ['report' => $report, 'ben' => $ben] = finishedSession($this);
    app('auth')->forgetGuards();

    $response = $this->getJson($report)->assertOk()->assertJsonPath('data.payments', null)->assertJsonPath('data.can_manage', false);

    expect($response->getContent())->toContain('Ana Cruz')->not->toContain('Ben Reyes')->not->toContain($ben->email)->not->toContain('user_id');
});

it('shows the money to whoever handles it', function (): void {
    ['report' => $report, 'ana' => $ana] = finishedSession($this);

    $this->getJson($report)->assertJsonPath('data.payments.collected', '0.00');
    $this->actingAs($ana, 'sanctum')->getJson($report)->assertJsonPath('data.payments', null);
});

it('makes a new version when a result is corrected', function (): void {
    ['report' => $report, 'url' => $url, 'match' => $match] = finishedSession($this);
    $this->getJson($report)->assertOk();
    $this->getJson($report)->assertJsonPath('data.version', 1);

    $this->postJson("{$url}/matches/{$match->id}/corrections", ['team_a_score' => 5, 'team_b_score' => 11, 'reason' => 'Sides were swapped'])->assertOk();

    $data = $this->getJson($report)->assertOk()->assertJsonPath('data.version', 2)->assertJsonPath('data.matches.0.score', '5-11')->json('data');
    expect($data['corrected_at'])->not->toBeNull()
        ->and($data['people'][$data['winners'][0]['ids'][0]]['name'])->toBe('Ben Reyes')
        ->and(EventReport::query()->count())->toBe(1);
});

it('has no report before the event is finished', function (): void {
    ['report' => $report] = sessionWithMatch($this);

    $this->getJson($report)->assertConflict();
    expect(EventReport::query()->count())->toBe(0);
});

it('keeps a private event\'s report private', function (): void {
    ['report' => $report, 'session' => $session, 'ana' => $ana] = finishedSession($this);
    EventVisibility::change($session->fresh(), 'private');

    $this->actingAs(reportPlayer('Stranger'), 'sanctum')->getJson($report)->assertNotFound();
    $this->actingAs($ana, 'sanctum')->getJson($report)->assertOk();
});

it('will not end a session while something is unsettled', function (string $key, Closure $unsettle): void {
    $made = sessionWithMatch($this);
    $made['match']->update(['status' => 'cancelled']);
    $unsettle($made);

    $checks = collect($this->getJson("{$made['url']}/completion")->assertOk()->json('data'))->keyBy('key');
    expect($checks[$key]['ok'])->toBeFalse()->and($checks[$key]['blocks'])->toBeTrue();
    $this->postJson("{$made['url']}/complete")->assertConflict();
    expect($made['session']->fresh()->status->value)->toBe('in_progress');
})->with([
    'a match being played' => ['matches', fn (array $made) => $made['match']->update(['status' => 'in_progress'])],
    'a score to check' => ['scores', function (array $made): void {
        $made['match']->update(['status' => 'completed', 'score' => '11-5', 'winner_side' => 0]);
        MatchResultSubmission::factory()->create(['open_play_match_id' => $made['match']->id, 'status' => 'pending']);
    }],
    'a change made offline' => ['sync', fn (array $made) => SyncConflict::query()->create([
        'user_id' => $made['host']->id, 'device_id' => 'phone-1', 'reason' => 'stale_version',
        'entity_type' => 'open_play_match', 'entity_id' => (string) $made['match']->id,
        'local_payload' => ['session_id' => (string) $made['session']->id], 'server_payload' => [], 'status' => 'open',
    ])],
]);

it('says when another device still runs the session offline', function (): void {
    ['session' => $session, 'host' => $host, 'url' => $url] = sessionWithMatch($this);
    OfflineEventHold::factory()->create(['event_type' => 'open_play', 'event_id' => $session->id, 'user_id' => $host->id, 'device_id' => 'tablet-1', 'device_label' => 'Front desk tablet']);

    $checks = collect($this->getJson("{$url}/completion")->assertOk()->json('data'))->keyBy('key');

    expect($checks['sync']['ok'])->toBeFalse()->and($checks['sync']['message'])->toContain('Front desk tablet');
});

it('ends without the playoffs only when the host says so', function (): void {
    ['session' => $session, 'match' => $match, 'url' => $url] = sessionWithMatch($this);
    $match->update(['stage' => 'playoff', 'status' => 'generated']);

    $this->postJson("{$url}/complete")->assertConflict();
    $this->postJson("{$url}/complete", ['skip_playoffs' => true])->assertOk();

    expect($match->fresh()->status->value)->toBe('cancelled')
        ->and(AuditLog::query()->where('action', 'open_play.session.completed')->sole()->new_values)->toBe(['skip_playoffs' => true]);
});

it('shows the checks to the host only', function (): void {
    ['url' => $url, 'ana' => $ana] = sessionWithMatch($this);

    $this->actingAs($ana, 'sanctum')->getJson("{$url}/completion")->assertForbidden();
});

it('reports a finished tournament with its podium', function (): void {
    $tournament = Tournament::factory()->create(['status' => 'completed', 'match_type' => 'singles', 'format' => 'round_robin', 'visibility' => 'public']);
    [$first, $second] = collect(['Ana Cruz', 'Ben Reyes'])->map(fn (string $name) => TournamentParticipant::query()->create([
        'tournament_id' => $tournament->id, 'user_id' => reportPlayer($name)->id, 'status' => 'registered',
    ]))->all();
    $tournament->matches()->create([
        'round_number' => 1, 'match_number' => 1, 'round_name' => 'Final', 'participant1_id' => $first->id, 'participant2_id' => $second->id,
        'winner_id' => $second->id, 'score' => '4-11', 'status' => 'completed',
    ]);

    $this->getJson("/api/v1/events/tournament/{$tournament->id}/report")
        ->assertOk()
        ->assertJsonPath('data.summary.participants', 2)
        ->assertJsonPath('data.summary.entries', 2)
        ->assertJsonPath('data.matches.0.winner_side', 1)
        ->assertJsonPath('data.matches.0.sides.1.name', 'Ben')
        ->assertJsonPath('data.standings.0.rows.0.name', 'Ben');
});

it('keeps the leaderboard and bracket of a finished session for its players only', function (): void {
    ['ana' => $ana, 'url' => $url] = finishedSession($this);

    $this->actingAs($ana, 'sanctum');
    $this->getJson("{$url}/leaderboard")->assertOk()->assertJsonPath('data.entries.0.wins', 1);
    $this->getJson("{$url}/playoffs/bracket")->assertOk();
    $this->postJson("{$url}/matchmake")->assertForbidden();

    $this->actingAs(reportPlayer('Someone Else'), 'sanctum');
    $this->getJson("{$url}/leaderboard")->assertForbidden();
    $this->getJson("{$url}/playoffs/bracket")->assertForbidden();
});
