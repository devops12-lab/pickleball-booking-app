<?php

use App\Models\GameMatch;
use App\Models\SyncConflict;
use App\Models\Tournament;
use App\Models\TournamentMatch;
use App\Models\TournamentParticipant;
use App\Models\User;
use App\Support\Compat\TournamentDraw;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/** A drawn four-player knockout: two semifinals with live matches, and the final waiting. */
function offlineKnockout(): Tournament
{
    $organizer = User::factory()->create(['account_status' => 'active']);
    $tournament = Tournament::factory()->create([
        'organizer_id' => $organizer->id,
        'host_type' => 'personal',
        'host_id' => $organizer->id,
        'format' => 'single_elimination',
        'match_type' => 'singles',
        'description' => 'Offline draw',
        'entry_fee' => 0,
        'max_teams' => 8,
        'status' => 'registration',
    ]);

    foreach (range(1, 4) as $seed) {
        TournamentParticipant::query()->create([
            'tournament_id' => $tournament->id,
            'user_id' => User::factory()->create()->id,
            'rating' => 1500 - $seed,
            'status' => 'confirmed',
        ]);
    }

    TournamentDraw::build($tournament, $tournament->participants()->with(['user', 'partner'])->get());
    $tournament->update(['status' => 'in_progress']);

    return $tournament->fresh();
}

/** @return list<TournamentMatch> */
function semifinals(Tournament $tournament): array
{
    return TournamentMatch::query()->where('tournament_id', $tournament->id)->where('round_number', 1)->orderBy('id')->get()->all();
}

function offlineResult(string $key, string $matchId, int $side, ?string $dependsOn = null): array
{
    return [
        'id' => "op-{$key}", 'idempotency_key' => $key, 'entity_type' => 'match_result', 'entity_id' => $matchId,
        'operation' => 'UPDATE', 'base_version' => 0, 'depends_on_operation_id' => $dependsOn,
        'payload' => ['match_id' => $matchId, 'winner_side' => $side, 'score' => $side === 0 ? '11-4' : '4-11'],
    ];
}

/** The holding device's step that gives its local final the server's id. */
function offlineFinal(Tournament $tournament, TournamentMatch $final, array $entries, ?string $dependsOn): array
{
    return [
        'id' => 'op-final', 'idempotency_key' => 'final-1', 'entity_type' => 'tournament_console', 'entity_id' => (string) $tournament->id,
        'client_temp_id' => 'tmp_tm_final', 'operation' => 'UPDATE', 'depends_on_operation_id' => $dependsOn,
        'payload' => ['tournament_id' => (string) $tournament->id, 'kind' => 'next_match', 'slot_id' => (string) $final->id, 'entries' => $entries],
    ];
}

test('the draw says where each winner goes next', function (): void {
    $tournament = offlineKnockout();
    [$one] = semifinals($tournament);

    $match = collect($this->actingAs($tournament->organizer)->getJson("/api/v1/tournaments/{$tournament->id}")->assertOk()->json('data.matches'))
        ->firstWhere('id', (string) $one->id);

    expect($match['next'])->toBe(['id' => (string) $one->next_match_id, 'side' => (int) $one->next_side]);
});

test('semifinals and a final run offline sync in order and crown the champion', function (): void {
    $tournament = offlineKnockout();
    [$one, $two] = semifinals($tournament);
    $final = TournamentMatch::query()->findOrFail($one->next_match_id);
    $entries = [(string) $one->participant1_id, (string) $two->participant1_id];
    if ((int) $one->next_side === 1) {
        $entries = array_reverse($entries);
    }

    $response = $this->actingAs($tournament->organizer)->postJson('/api/v1/sync/push', [
        'device_id' => 'host-tablet',
        'operations' => [
            offlineResult('semi-1', (string) $one->match_id, 0),
            offlineResult('semi-2', (string) $two->match_id, 0),
            offlineFinal($tournament, $final, $entries, 'op-semi-2'),
            offlineResult('final-result', 'tmp_tm_final', 0, 'op-final'),
        ],
    ])->assertOk();

    $final->refresh();
    expect(collect($response->json('data.results'))->pluck('status')->all())->toBe(['applied', 'applied', 'applied', 'applied'])
        ->and($response->json('data.id_mappings.tmp_tm_final'))->toBe((string) $final->match_id)
        ->and(GameMatch::query()->findOrFail($final->match_id)->winner_side)->toBe(0)
        ->and($tournament->fresh())->status->toBe('completed')->champion_participant_id->toBe((int) $entries[0]);
});

test('when an earlier result came out differently, the offline final is held for review', function (): void {
    $tournament = offlineKnockout();
    [$one, $two] = semifinals($tournament);
    $final = TournamentMatch::query()->findOrFail($one->next_match_id);
    // The device thought side A won both semifinals; online, side B won the second one.
    $this->actingAs($tournament->organizer)->postJson('/api/v1/sync/push', [
        'device_id' => 'umpire-phone',
        'operations' => [offlineResult('semi-2-online', (string) $two->match_id, 1)],
    ])->assertOk();
    $expected = (int) $one->next_side === 0
        ? [(string) $one->participant1_id, (string) $two->participant1_id]
        : [(string) $two->participant1_id, (string) $one->participant1_id];

    $results = $this->actingAs($tournament->organizer)->postJson('/api/v1/sync/push', [
        'device_id' => 'host-tablet',
        'operations' => [
            offlineResult('semi-1', (string) $one->match_id, 0),
            offlineFinal($tournament, $final, $expected, 'op-semi-1'),
            offlineResult('final-result', 'tmp_tm_final', 0, 'op-final'),
        ],
    ])->assertOk()->json('data.results');

    expect(collect($results)->pluck('status')->all())->toBe(['applied', 'conflict', 'failed'])
        ->and($results[1]['error_code'])->toBe('bracket_changed')
        ->and(SyncConflict::query()->where('reason', 'bracket_changed')->count())->toBe(1)
        ->and(GameMatch::query()->findOrFail($final->fresh()->match_id)->status)->not->toBe('completed')
        ->and($tournament->fresh()->status)->toBe('in_progress');
});

test('only the people who run the tournament can set up its matches', function (): void {
    $tournament = offlineKnockout();
    [$one] = semifinals($tournament);
    $final = TournamentMatch::query()->findOrFail($one->next_match_id);

    $result = $this->actingAs(User::factory()->create(['account_status' => 'active']))->postJson('/api/v1/sync/push', [
        'device_id' => 'stranger',
        'operations' => [offlineFinal($tournament, $final, ['1', '2'], null)],
    ])->assertOk()->json('data.results.0');

    expect($result['status'])->toBe('rejected')->and($result['error_code'])->toBe('unauthorized');
});
