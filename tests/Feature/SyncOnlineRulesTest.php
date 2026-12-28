<?php

use App\Models\Court;
use App\Models\GameMatch;
use App\Models\MatchPlayer;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Models\PlayerProfile;
use App\Models\Role;
use App\Models\SyncConflict;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\Tournament;
use App\Models\TournamentMatch;
use App\Models\User;
use App\Models\VenueProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['sync.enabled' => true, 'sync.tracking_enabled' => true]);
});

function syncVenue(array $settings = []): Tenant
{
    $venue = Tenant::factory()->create(['status' => 'active']);
    VenueProfile::query()->updateOrCreate(['tenant_id' => $venue->id], [
        'status' => 'active',
        'timezone' => 'Asia/Manila',
        'settings' => $settings,
    ]);

    return $venue;
}

function syncUser(array $attributes = []): User
{
    $user = User::factory()->create(['account_status' => 'active', ...$attributes]);
    PlayerProfile::query()->updateOrCreate(['user_id' => $user->id], ['display_name' => $user->name]);

    return $user;
}

function syncStaff(Tenant $venue): User
{
    $staff = syncUser();
    TenantUser::query()->create([
        'tenant_id' => $venue->id,
        'user_id' => $staff->id,
        'role_id' => Role::query()->firstOrCreate(['name' => 'staff'], ['label' => 'Staff'])->id,
        'staff_role' => 'manager',
        'status' => 'active',
    ]);

    return $staff;
}

function organizerSession(Tenant $venue, User $host, array $attributes = []): OpenPlaySession
{
    $court = Court::factory()->create(['tenant_id' => $venue->id, 'is_active' => true]);
    $session = OpenPlaySession::factory()->create([
        'tenant_id' => $venue->id,
        'court_id' => $court->id,
        'organizer_type' => 'personal',
        'organizer_id' => $host->id,
        'host_id' => $host->id,
        'starts_at' => now()->addDay(),
        'ends_at' => now()->addDay()->addHours(3),
        'registration_deadline' => now()->addDay(),
        'max_participants' => 8,
        'members_only' => false,
        'fee' => 0,
        'member_fee' => 0,
        'status' => 'published',
        ...$attributes,
    ]);
    $session->courts()->sync([$court->id]);

    return $session;
}

function liveMatch(User $scorer, array $attributes = []): GameMatch
{
    $match = GameMatch::query()->create([
        'match_type' => 'singles',
        'category' => 'casual',
        'format' => ['target' => 11, 'win_by' => 2, 'best_of' => 1, 'scoring' => 'rally'],
        'status' => 'in_progress',
        'first_serving' => 0,
        'scorer_id' => $scorer->id,
        'created_by' => $scorer->id,
        'score' => '',
        ...$attributes,
    ]);

    foreach ([0, 1] as $side) {
        MatchPlayer::query()->create(['match_id' => $match->id, 'user_id' => syncUser()->id, 'side' => $side, 'position' => 0]);
    }

    return $match;
}

/** @param list<array<string, mixed>> $operations */
function pushOffline(User $user, array $operations, string $device = 'phone-1'): TestResponse
{
    return test()->actingAs($user, 'sanctum')->postJson('/api/v1/sync/push', [
        'device_id' => $device,
        'operations' => array_map(fn (array $operation, int $index): array => [
            'id' => "{$device}-{$index}-".($operation['key'] ?? 'op'),
            'idempotency_key' => "{$device}-{$index}-".($operation['key'] ?? 'op'),
            'operation' => 'UPDATE',
            ...$operation,
        ], $operations, array_keys($operations)),
    ])->assertOk();
}

function pointFor(GameMatch $match, int $side, string $uuid): array
{
    return [
        'key' => $uuid,
        'entity_type' => 'match_score_event',
        'entity_id' => (string) $match->id,
        'operation' => 'CREATE',
        'base_version' => 1,
        'payload' => ['match_id' => (string) $match->id, 'event_uuid' => $uuid, 'type' => 'rally', 'winner' => $side],
    ];
}

function resultFor(GameMatch $match, int $side, string $score): array
{
    return [
        'key' => "result-{$side}-{$score}",
        'entity_type' => 'match_result',
        'entity_id' => (string) $match->id,
        'base_version' => 1,
        'payload' => ['winner_side' => $side, 'score' => $score],
    ];
}

test('every point queued on one phone counts, followed by the result', function (): void {
    $scorer = syncUser();
    $match = liveMatch($scorer);

    $response = pushOffline($scorer, [
        pointFor($match, 0, 'p-1'),
        pointFor($match, 0, 'p-2'),
        pointFor($match, 1, 'p-3'),
        resultFor($match, 0, '11-4'),
    ]);

    expect($response->json('data.results.*.status'))->toBe(['applied', 'applied', 'applied', 'applied'])
        ->and($match->events()->count())->toBe(3)
        ->and($match->fresh())->status->toBe('completed')->winner_side->toBe(0)->score->toBe('11-4');
});

test('a point is refused once the match has a result', function (): void {
    $scorer = syncUser();
    $match = liveMatch($scorer, ['status' => 'completed', 'winner_side' => 1, 'score' => '5-11']);

    $response = pushOffline($scorer, [pointFor($match, 0, 'late')]);

    $response->assertJsonPath('data.results.0.status', 'conflict');
    expect($match->events()->count())->toBe(0)
        ->and($match->fresh())->score->toBe('5-11')->winner_side->toBe(1);
});

test('only the scorer or the organizer scores offline', function (string $who): void {
    $venue = syncVenue();
    $host = syncUser(['organizer_status' => 'approved']);
    $session = organizerSession($venue, $host);
    $match = liveMatch($host, ['session_id' => $session->id, 'venue_id' => $venue->id]);
    $actor = $who === 'player' ? $match->players()->firstOrFail()->user : syncStaff($venue);

    $response = pushOffline($actor, [pointFor($match, 0, 'p-1'), resultFor($match, 0, '11-0')]);

    expect($response->json('data.results.*.error_code'))->toBe(['unauthorized', 'unauthorized'])
        ->and($match->fresh()->status)->toBe('in_progress');
})->with(['player', 'venue staff']);

test('a stored score conflict cannot be applied over a finished match', function (): void {
    $scorer = syncUser();
    $match = liveMatch($scorer, ['status' => 'completed', 'winner_side' => 1, 'score' => '5-11']);
    pushOffline($scorer, [pointFor($match, 0, 'late')]);

    $this->postJson('/api/v1/sync/conflicts/'.SyncConflict::query()->sole()->id.'/resolve', ['resolution' => 'apply_local'])
        ->assertForbidden();

    expect($match->events()->count())->toBe(0);
});

test('an offline open play result counts the game like an online one and cannot be replaced', function (): void {
    $host = syncUser(['organizer_status' => 'approved']);
    $session = organizerSession(syncVenue(), $host, ['status' => 'in_progress']);
    $winner = OpenPlayParticipant::factory()->create(['open_play_session_id' => $session->id, 'participant_state' => 'playing', 'status' => 'checked_in', 'games_played' => 0]);
    $loser = OpenPlayParticipant::factory()->create(['open_play_session_id' => $session->id, 'participant_state' => 'playing', 'status' => 'checked_in', 'games_played' => 0]);
    $match = OpenPlayMatch::query()->create([
        'open_play_session_id' => $session->id,
        'team_a' => [$winner->id],
        'team_b' => [$loser->id],
        'status' => 'in_progress',
    ]);
    $result = fn (int $side, string $score): array => [
        'key' => "op-{$score}",
        'entity_type' => 'open_play_match',
        'entity_id' => (string) $match->id,
        'payload' => ['status' => 'completed', 'winner_side' => $side, 'score' => $score],
    ];

    $response = pushOffline($host, [$result(0, '11-7'), $result(1, '7-11')]);

    expect($response->json('data.results.*.status'))->toBe(['applied', 'conflict'])
        ->and($match->fresh())->status->value->toBe('completed')->score->toBe('11-7')
        ->and((int) $winner->fresh()->games_played)->toBe(1)
        ->and((int) $loser->fresh()->games_played)->toBe(1);
});

test('a player cannot check in, queue or join past the rules offline', function (): void {
    $host = syncUser(['organizer_status' => 'approved']);
    $player = syncUser();
    $closed = organizerSession(syncVenue(), $host, ['registration_deadline' => now()->subHour()]);
    $open = organizerSession(syncVenue(), $host, ['status' => 'in_progress']);
    $mine = OpenPlayParticipant::factory()->create([
        'open_play_session_id' => $open->id,
        'user_id' => $player->id,
        'status' => 'registered',
        'participant_state' => 'registered',
        'check_in_status' => 'pending',
        'queue_state' => null,
    ]);

    $response = pushOffline($player, [
        ['entity_type' => 'open_play_participant', 'operation' => 'CREATE', 'payload' => ['session_id' => (string) $closed->id]],
        ['entity_type' => 'open_play_participant', 'entity_id' => (string) $mine->id, 'payload' => [
            'session_id' => (string) $open->id, 'check_in_status' => 'checked_in', 'queue_state' => 'waiting',
        ]],
    ]);

    expect($response->json('data.results.0.error_message'))->toBe('Registration for this session has closed.')
        ->and($response->json('data.results.1.error_code'))->toBe('unauthorized')
        ->and($closed->participants()->count())->toBe(0)
        ->and($mine->fresh())->status->toBe('registered')->queue_state->toBeNull();
});

test('a player who left can register again', function (): void {
    $player = syncUser();
    $session = organizerSession(syncVenue(), syncUser(['organizer_status' => 'approved']));
    OpenPlayParticipant::factory()->create([
        'open_play_session_id' => $session->id,
        'user_id' => $player->id,
        'status' => 'cancelled',
        'participant_state' => 'withdrawn',
    ]);

    $this->actingAs($player, 'sanctum')->postJson("/api/v1/open-play/{$session->id}/register")->assertCreated();

    expect($session->participants()->sole())->status->toBe('registered')->participant_state->value->toBe('registered');
});

test('an offline session follows the venue approval and host rules', function (string $organizerType, array $expected): void {
    $venue = syncVenue(['require_open_play_approval' => true]);
    $court = Court::factory()->create(['tenant_id' => $venue->id, 'is_active' => true]);
    $organizer = syncUser(['organizer_status' => 'approved']);
    bookCourt($organizer, $court, now()->addDays(2)->subHour(), now()->addDays(2)->addHours(3));

    $response = pushOffline($organizer, [[
        'entity_type' => 'open_play_session',
        'entity_id' => 'tmp_session_1',
        'client_temp_id' => 'tmp_session_1',
        'operation' => 'CREATE',
        'payload' => [
            'organizer_type' => $organizerType,
            'organizer_id' => (string) ($organizerType === 'venue' ? $venue->id : $organizer->id),
            'venue_id' => (string) $venue->id,
            'court_ids' => [(string) $court->id],
            'title' => 'Offline night',
            'starts_at' => now()->addDays(2)->toIso8601String(),
            'ends_at' => now()->addDays(2)->addHours(2)->toIso8601String(),
            'capacity' => 8,
            'fee' => '100',
        ],
    ]]);

    expect($response->json('data.results.0.status'))->toBe($expected['result'])
        ->and(OpenPlaySession::query()->first()?->getRawOriginal('status'))->toBe($expected['stored']);
})->with([
    'own name waits for the venue' => ['personal', ['result' => 'applied', 'stored' => 'pending_approval']],
    'pretending to be the venue' => ['venue', ['result' => 'rejected', 'stored' => null]],
]);

test('an offline tournament match needs a result and its organizer', function (string $who, string $errorCode): void {
    $venue = syncVenue();
    $organizer = syncUser(['organizer_status' => 'approved']);
    $tournament = Tournament::factory()->create([
        'tenant_id' => $venue->id,
        'venue_id' => $venue->id,
        'organizer_id' => $organizer->id,
        'host_type' => 'personal',
        'host_id' => $organizer->id,
        'status' => 'in_progress',
        'entry_fee' => 0,
        'max_teams' => 8,
    ]);
    $slot = TournamentMatch::query()->create([
        'tournament_id' => $tournament->id,
        'round_number' => 1,
        'match_number' => 1,
        'status' => 'scheduled',
    ]);

    $response = pushOffline($who === 'organizer' ? $organizer : syncStaff($venue), [[
        'entity_type' => 'tournament_match',
        'entity_id' => (string) $slot->id,
        'payload' => ['status' => 'completed'],
    ]]);

    expect($response->json('data.results.0.error_code'))->toBe($errorCode)
        ->and($slot->fresh()->status)->toBe('scheduled');
})->with([
    'organizer' => ['organizer', 'result_required'],
    'venue staff' => ['staff', 'unauthorized'],
]);

test('an unexpected failure never shows technical details', function (): void {
    $response = pushOffline(syncUser(), [[
        'entity_type' => 'booking',
        'operation' => 'CREATE',
        'payload' => ['court_id' => (string) Court::factory()->create()->id, 'starts_at' => 'not a date', 'ends_at' => 'x'],
    ]]);

    $response->assertJsonPath('data.results.0.status', 'failed')
        ->assertJsonPath('data.results.0.error_message', "This change couldn't be saved. Refresh to see the latest status, then make it again.");
});
