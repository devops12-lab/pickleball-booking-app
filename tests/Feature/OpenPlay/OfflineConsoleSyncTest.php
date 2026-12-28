<?php

use App\Enums\MatchLifecycleStatus;
use App\Models\OfflineEventHold;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySchedule;
use App\Models\OpenPlaySession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->session = OpenPlaySession::factory()->inProgress()->create(['play_mode' => 'doubles']);
    $this->host = User::query()->findOrFail($this->session->host_id);
    $this->players = OpenPlayParticipant::factory()->count(8)->waiting()->create(['open_play_session_id' => $this->session->id]);
    OfflineEventHold::factory()->create(['event_id' => $this->session->id, 'user_id' => $this->host->id, 'device_id' => 'host-tablet']);
});

/**
 * @param  array<string, mixed>  $payload
 */
function consoleStep(OpenPlaySession $session, string $id, array $payload, ?string $tempId = null): array
{
    return [
        'id' => "op-{$id}",
        'idempotency_key' => "idem-{$id}",
        'entity_type' => 'open_play_console',
        'entity_id' => (string) $session->id,
        'client_temp_id' => $tempId,
        'operation' => 'UPDATE',
        'payload' => ['session_id' => (string) $session->id, ...$payload],
    ];
}

test("the holder's offline steps replay in order: a match is made, called, started and finished", function (): void {
    $four = $this->players->take(4)->pluck('id')->map(fn ($id): string => (string) $id)->all();

    $results = $this->actingAs($this->host)->postJson('/api/v1/sync/push', [
        'device_id' => 'host-tablet',
        'operations' => [
            consoleStep($this->session, 'make', ['kind' => 'create_match', 'body' => ['participant_ids' => $four]], 'tmp_match_1'),
            consoleStep($this->session, 'call', ['kind' => 'match', 'match_id' => 'tmp_match_1', 'action' => 'call']),
            consoleStep($this->session, 'start', ['kind' => 'match', 'match_id' => 'tmp_match_1', 'action' => 'start']),
            consoleStep($this->session, 'finish', ['kind' => 'match', 'match_id' => 'tmp_match_1', 'action' => 'complete', 'body' => ['winner_side' => 0]]),
        ],
    ])->assertOk()->json('data');

    expect(collect($results['results'])->pluck('status')->all())->toBe(['applied', 'applied', 'applied', 'applied']);
    $match = OpenPlayMatch::query()->findOrFail((int) $results['id_mappings']['tmp_match_1']);
    expect($match->status)->toBe(MatchLifecycleStatus::Completed)
        ->and($match->winner_side)->toBe(0)
        ->and(collect([...$match->team_a, ...$match->team_b])->sort()->values()->all())->toBe(collect($four)->map(fn ($id): int => (int) $id)->sort()->values()->all());
});

test('while one device runs the session offline, another cannot make matches online, but the desk can check people in', function (): void {
    $four = $this->players->take(4)->pluck('id')->all();
    $url = "/api/v1/open-play/{$this->session->id}/manual-match";

    $this->actingAs($this->host)->withHeader('X-Device-Id', 'host-phone')->postJson($url, ['participant_ids' => $four])
        ->assertConflict()->assertJsonPath('errors.hold.0.device_id', 'host-tablet');
    $this->actingAs($this->host)->withHeader('X-Device-Id', 'host-tablet')->postJson($url, ['participant_ids' => $four])->assertCreated();

    $late = OpenPlayParticipant::factory()->create(['open_play_session_id' => $this->session->id, 'status' => 'registered']);
    $this->actingAs($this->host)->withHeader('X-Device-Id', 'host-phone')
        ->postJson("/api/v1/open-play/{$this->session->id}/participants/{$late->id}/check-in")->assertSuccessful();
});

test('the server does not plan matches of its own while a device holds the session', function (): void {
    $this->session->forceFill(['automation_mode' => 'full_auto'])->save();

    $this->actingAs($this->host)->withHeader('X-Device-Id', 'host-phone')->getJson("/api/v1/open-play/{$this->session->id}/dashboard");

    expect(OpenPlayMatch::query()->where('open_play_session_id', $this->session->id)->count())->toBe(0);

    // The holder's own device still gets automatic planning.
    $this->actingAs($this->host)->withHeader('X-Device-Id', 'host-tablet')->getJson("/api/v1/open-play/{$this->session->id}/dashboard")->assertOk();
    expect(OpenPlayMatch::query()->where('open_play_session_id', $this->session->id)->count())->toBeGreaterThan(0);
});

test('only the people who run the session can send console steps', function (): void {
    $player = User::query()->findOrFail($this->players->first()->user_id);

    $result = $this->actingAs($player)->postJson('/api/v1/sync/push', [
        'device_id' => 'player-phone',
        'operations' => [consoleStep($this->session, 'rest', ['kind' => 'participant', 'participant_id' => (string) $this->players->first()->id, 'control' => 'rest'])],
    ])->assertOk()->json('data.results.0');

    expect($result['status'])->toBe('rejected')->and($result['error_code'])->toBe('unauthorized');
});

test('a co-host removed while offline cannot send what they did on their device', function (): void {
    $helper = User::factory()->create();
    $this->session->cohosts()->attach($helper->id, ['added_by' => $this->host->id]);
    OfflineEventHold::query()->update(['user_id' => $helper->id, 'device_id' => 'helper-phone']);
    $made = fn (string $id): array => ['device_id' => 'helper-phone', 'operations' => [consoleStep($this->session, $id, ['kind' => 'create_match', 'body' => ['participant_ids' => $this->players->take(4)->pluck('id')->all()]])]];

    $this->session->cohosts()->detach($helper->id);
    $refused = $this->actingAs($helper)->postJson('/api/v1/sync/push', $made('late'))->assertOk()->json('data.results.0');

    expect($refused['status'])->not->toBe('applied')
        ->and(OpenPlayMatch::query()->where('open_play_session_id', $this->session->id)->exists())->toBeFalse();
});

test('check-ins saved offline on the desk device sync while another device holds the session; other steps from it are held', function (): void {
    $late = OpenPlayParticipant::factory()->create(['open_play_session_id' => $this->session->id, 'status' => 'registered']);

    $results = $this->actingAs($this->host)->postJson('/api/v1/sync/push', [
        'device_id' => 'desk-laptop',
        'operations' => [
            consoleStep($this->session, 'desk-check-in', ['kind' => 'participant', 'participant_id' => (string) $late->id, 'control' => 'check-in']),
            consoleStep($this->session, 'desk-rest', ['kind' => 'participant', 'participant_id' => (string) $this->players[0]->id, 'control' => 'rest']),
        ],
    ])->assertOk()->json('data.results');

    expect(collect($results)->pluck('status')->all())->toBe(['applied', 'conflict'])
        ->and($results[1]['error_code'])->toBe('held_by_other_device')
        ->and($late->fresh()->status)->not->toBe('registered');
});

/** A saved plan of one round, with this session's first eight players on it. */
function offlinePlan(OpenPlaySession $session, $players): OpenPlaySchedule
{
    $schedule = OpenPlaySchedule::query()->create([
        'open_play_session_id' => $session->id, 'format' => 'rotating', 'seed' => 1, 'created_by' => $session->host_id,
        'settings' => ['target' => 'rounds', 'amount' => 1, 'minutes' => 15, 'break' => 3, 'synchronized' => false],
    ]);
    $ids = $players->pluck('id')->all();

    foreach ([[0, 1, 2, 3], [4, 5, 6, 7]] as $index => [$a, $b, $c, $d]) {
        $schedule->slots()->create(['round_number' => 1, 'position' => $index + 1, 'team_a' => [$ids[$a], $ids[$b]], 'team_b' => [$ids[$c], $ids[$d]]]);
    }

    return $schedule->load('slots');
}

test('a scheduled match played offline fills its place on the schedule once', function (): void {
    [$first, $second] = offlinePlan($this->session, $this->players)->slots->all();
    [$a1, $a2, $b1, $b2] = $this->players->take(4)->pluck('id')->map(fn ($id): string => (string) $id)->all();
    $steps = [
        consoleStep($this->session, 'make', ['kind' => 'create_match', 'body' => ['participant_ids' => [$a1, $b1, $b2, $a2], 'schedule_match_id' => (string) $first->id]], 'tmp_plan_1'),
        consoleStep($this->session, 'call', ['kind' => 'match', 'match_id' => 'tmp_plan_1', 'action' => 'call']),
        consoleStep($this->session, 'start', ['kind' => 'match', 'match_id' => 'tmp_plan_1', 'action' => 'start']),
        consoleStep($this->session, 'finish', ['kind' => 'match', 'match_id' => 'tmp_plan_1', 'action' => 'complete', 'body' => ['winner_side' => 0]]),
    ];

    foreach ([1, 2] as $_) {
        $this->actingAs($this->host)->postJson('/api/v1/sync/push', ['device_id' => 'host-tablet', 'operations' => $steps])->assertOk();
    }

    expect($first->fresh()->state())->toBe('done')
        ->and($second->fresh()->state())->toBe('planned')
        ->and(OpenPlayMatch::query()->where('open_play_session_id', $this->session->id)->count())->toBe(1);
});

test('a match that no longer fits the schedule is kept as a match of its own', function (): void {
    [, $second] = offlinePlan($this->session, $this->players)->slots->all();
    $four = $this->players->take(4)->pluck('id')->map(fn ($id): string => (string) $id)->all();

    $this->actingAs($this->host)->postJson('/api/v1/sync/push', ['device_id' => 'host-tablet', 'operations' => [
        consoleStep($this->session, 'make', ['kind' => 'create_match', 'body' => ['participant_ids' => $four, 'schedule_match_id' => (string) $second->id]], 'tmp_other'),
    ]])->assertOk()->assertJsonPath('data.results.0.status', 'applied');

    expect($second->fresh()->state())->toBe('planned')
        ->and(OpenPlayMatch::query()->where('open_play_session_id', $this->session->id)->count())->toBe(1);
});

test("the live dashboard carries what is left of the schedule for the host's device", function (): void {
    $schedule = offlinePlan($this->session, $this->players);

    $this->actingAs($this->host)->withHeader('X-Device-Id', 'host-phone')->getJson("/api/v1/open-play/{$this->session->id}/dashboard")
        ->assertOk()
        ->assertJsonCount(2, 'data.schedules.0.plan')
        ->assertJsonPath('data.schedules.0.plan.0.id', (string) $schedule->slots[0]->id)
        ->assertJsonPath('data.schedules.0.plan.0.team_a', array_map('strval', $schedule->slots[0]->team_a))
        ->assertJsonPath('data.session.partner_pairs', null);
});
