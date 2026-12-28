<?php

use App\Models\GameMatch;
use App\Models\MatchEvent;
use App\Models\MatchPlayer;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->scorer = User::factory()->create(['account_status' => 'active']);
    [$a, $b] = User::factory()->count(2)->create(['account_status' => 'active']);
    $this->match = GameMatch::create([
        'match_type' => 'singles',
        'category' => 'casual',
        'format' => ['target' => 11, 'win_by' => 2, 'best_of' => 1, 'scoring' => 'rally'],
        'status' => 'in_progress',
        'first_serving' => 0,
        'scorer_id' => $this->scorer->id,
        'created_by' => $this->scorer->id,
        'score' => '0-0',
    ]);
    MatchPlayer::create(['match_id' => $this->match->id, 'user_id' => $a->id, 'side' => 0, 'position' => 0]);
    MatchPlayer::create(['match_id' => $this->match->id, 'user_id' => $b->id, 'side' => 1, 'position' => 0]);
});

/**
 * @param  list<array{0: string, 1: int|null}>  $taps  [event id, winner side] pairs, null winner for an undo
 */
function offlineTaps(GameMatch $match, int $base, array $taps): array
{
    return array_map(fn (array $tap): array => [
        'id' => "op-{$tap[0]}",
        'idempotency_key' => $tap[0],
        'entity_type' => 'match_score_event',
        'entity_id' => (string) $match->id,
        'operation' => 'CREATE',
        'base_version' => $base,
        'payload' => ['match_id' => (string) $match->id, 'event_uuid' => $tap[0], 'type' => $tap[1] === null ? 'undo' : 'rally', 'winner' => $tap[1]],
    ], $taps);
}

test('the scorer gets every tap in the match details, others do not', function (): void {
    $this->actingAs($this->scorer)->postJson("/api/v1/matches/{$this->match->id}/score-events", ['event_uuid' => 'online-1', 'winner' => 0])->assertOk();

    $this->actingAs($this->scorer)->getJson("/api/v1/matches/{$this->match->id}")
        ->assertOk()
        ->assertJsonPath('data.events.0.uuid', 'online-1')
        ->assertJsonPath('data.events.0.winner', 0)
        ->assertJsonPath('data.version', 1);
    $this->actingAs(User::factory()->create(['account_status' => 'active']))->getJson("/api/v1/matches/{$this->match->id}")
        ->assertJsonMissingPath('data.events');
});

test('taps scored offline after points scored online all apply, in order', function (): void {
    foreach (['online-1', 'online-2'] as $uuid) {
        $this->actingAs($this->scorer)->postJson("/api/v1/matches/{$this->match->id}/score-events", ['event_uuid' => $uuid, 'winner' => 0])->assertOk();
    }

    // The device saw 2 taps when the connection dropped, then scored three more.
    $results = $this->actingAs($this->scorer)->postJson('/api/v1/sync/push', [
        'device_id' => 'scorer-phone',
        'operations' => offlineTaps($this->match, 2, [['off-1', 1], ['off-2', 0], ['off-3', null]]),
    ])->assertOk()->json('data.results');

    expect(collect($results)->pluck('status')->all())->toBe(['applied', 'applied', 'applied'])
        ->and(MatchEvent::query()->where('match_id', $this->match->id)->orderBy('seq')->pluck('event_uuid')->all())
        ->toBe(['online-1', 'online-2', 'off-1', 'off-2', 'off-3'])
        ->and($this->match->fresh()->score)->toBe('2-1');
});

test('sending the same taps again after a lost answer adds nothing', function (): void {
    $batch = ['device_id' => 'scorer-phone', 'operations' => offlineTaps($this->match, 0, [['off-1', 0], ['off-2', 0]])];

    $this->actingAs($this->scorer)->postJson('/api/v1/sync/push', $batch)->assertOk();
    $replay = $this->actingAs($this->scorer)->postJson('/api/v1/sync/push', $batch)->assertOk()->json('data.results');

    expect(collect($replay)->pluck('status')->all())->toBe(['applied', 'applied'])
        ->and(MatchEvent::query()->where('match_id', $this->match->id)->count())->toBe(2);
});

test('taps from a device that missed points scored elsewhere go to review, not onto the score', function (): void {
    $this->actingAs($this->scorer)->postJson("/api/v1/matches/{$this->match->id}/score-events", ['event_uuid' => 'online-1', 'winner' => 0])->assertOk();

    $result = $this->actingAs($this->scorer)->postJson('/api/v1/sync/push', [
        'device_id' => 'old-tablet',
        'operations' => offlineTaps($this->match, 0, [['stale-1', 1]]),
    ])->assertOk()->json('data.results.0');

    expect($result['status'])->toBe('conflict')
        ->and($result['error_code'])->toBe('score_divergence')
        ->and(MatchEvent::query()->where('match_id', $this->match->id)->count())->toBe(1);
});

test('a result made offline is checked again, and a second different result is not applied', function (): void {
    $this->actingAs($this->scorer)->postJson('/api/v1/sync/push', [
        'device_id' => 'scorer-phone',
        'operations' => [
            ...offlineTaps($this->match, 0, array_map(fn (int $n): array => ["win-{$n}", 0], range(1, 11))),
            [
                'id' => 'op-result', 'idempotency_key' => 'result-1', 'entity_type' => 'match_result',
                'entity_id' => (string) $this->match->id, 'operation' => 'UPDATE', 'base_version' => 0, 'payload' => [],
            ],
        ],
    ])->assertOk()->assertJsonPath('data.results.11.status', 'applied');

    $finished = $this->match->fresh();
    expect($finished->status)->not->toBe('in_progress')->and($finished->winner_side)->toBe(0);

    $second = $this->actingAs($this->scorer)->postJson('/api/v1/sync/push', [
        'device_id' => 'other-phone',
        'operations' => [[
            'id' => 'op-result-2', 'idempotency_key' => 'result-2', 'entity_type' => 'match_result',
            'entity_id' => (string) $this->match->id, 'operation' => 'UPDATE', 'base_version' => 11, 'payload' => ['winner_side' => 1],
        ]],
    ])->assertOk()->json('data.results.0');

    expect($second['status'])->not->toBe('applied')
        ->and($this->match->fresh()->winner_side)->toBe(0);
});
