<?php

use App\Models\AuditLog;
use App\Models\OfflineEventHold;
use App\Models\OpenPlaySession;
use App\Models\SyncConflict;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->session = OpenPlaySession::factory()->inProgress()->create(['title' => 'Friday Night Dinks']);
    $this->host = $this->session->host;
});

function holdRequest(OpenPlaySession $session, string $device, array $extra = []): array
{
    return ['event_type' => 'open_play', 'event_id' => $session->id, 'device_id' => $device, ...$extra];
}

/** A host's offline rename of the session, sent from one device. */
function renameFrom(object $test, User $user, OpenPlaySession $session, string $device, string $title): array
{
    return $test->actingAs($user)->postJson('/api/v1/sync/push', [
        'device_id' => $device,
        'operations' => [[
            'id' => 'op-'.md5($device.$title),
            'idempotency_key' => 'idem-'.md5($device.$title),
            'entity_type' => 'open_play_session',
            'entity_id' => (string) $session->id,
            'operation' => 'UPDATE',
            'payload' => ['title' => $title],
        ]],
    ])->assertOk()->json('data.results.0');
}

test('the host takes the hold, renews it on the same device, and sees who has it from another', function (): void {
    $this->actingAs($this->host)->postJson('/api/v1/sync/holds', holdRequest($this->session, 'tablet-1', ['device_label' => 'Chrome on Android']))
        ->assertOk()->assertJsonPath('data.status', 'taken')->assertJsonPath('data.held_here', true);
    $this->actingAs($this->host)->postJson('/api/v1/sync/holds', holdRequest($this->session, 'tablet-1'))
        ->assertOk()->assertJsonPath('data.status', 'renewed');

    $this->actingAs($this->host)->postJson('/api/v1/sync/holds', holdRequest($this->session, 'phone-2'))
        ->assertConflict()
        ->assertJsonPath('errors.hold.0.hold.device_label', 'Chrome on Android')
        ->assertJsonPath('errors.hold.0.held_here', false);
    $this->actingAs($this->host)->getJson('/api/v1/sync/holds?'.http_build_query(holdRequest($this->session, 'phone-2')))
        ->assertOk()->assertJsonPath('data.can_hold', true)->assertJsonPath('data.hold.device_id', 'tablet-1');
});

test('taking over ends the other hold, and is recorded in the audit log', function (): void {
    $this->actingAs($this->host)->postJson('/api/v1/sync/holds', holdRequest($this->session, 'tablet-1'))->assertOk();

    $this->actingAs($this->host)->postJson('/api/v1/sync/holds', holdRequest($this->session, 'phone-2', ['take_over' => true]))
        ->assertOk()->assertJsonPath('data.status', 'taken')->assertJsonPath('data.hold.device_id', 'phone-2');

    expect(OfflineEventHold::query()->where('device_id', 'tablet-1')->first())
        ->end_reason->toBe(OfflineEventHold::ENDED_TAKEN_OVER)
        ->active_key->toBeNull()
        ->and(AuditLog::query()->where('action', 'offline_hold.taken_over')->count())->toBe(1);
});

test('only the people who run an event can hold it', function (): void {
    $player = User::factory()->create(['account_status' => 'active']);

    $this->actingAs($player)->postJson('/api/v1/sync/holds', holdRequest($this->session, 'phone-9'))->assertForbidden();
    $this->actingAs($player)->getJson('/api/v1/sync/holds?'.http_build_query(holdRequest($this->session, 'phone-9')))
        ->assertOk()->assertJsonPath('data.can_hold', false)->assertJsonPath('data.hold', null);
});

test("a change from a device that doesn't hold the event becomes a conflict, the holder's applies", function (): void {
    OfflineEventHold::factory()->create(['event_id' => $this->session->id, 'user_id' => $this->host->id, 'device_id' => 'tablet-1']);

    $blocked = renameFrom($this, $this->host, $this->session, 'phone-2', 'Renamed on the phone');
    expect($blocked['status'])->toBe('conflict')
        ->and($blocked['error_code'])->toBe('held_by_other_device')
        ->and($this->session->fresh()->title)->toBe('Friday Night Dinks')
        ->and(SyncConflict::query()->where('reason', 'held_by_other_device')->count())->toBe(1);

    expect(renameFrom($this, $this->host, $this->session, 'tablet-1', 'Renamed on the tablet')['status'])->toBe('applied')
        ->and($this->session->fresh()->title)->toBe('Renamed on the tablet');
});

test('without a live hold, changes apply as before, and a lapsed hold can be taken by another device', function (): void {
    expect(renameFrom($this, $this->host, $this->session, 'phone-2', 'No hold at all')['status'])->toBe('applied');

    OfflineEventHold::factory()->create(['event_id' => $this->session->id, 'user_id' => $this->host->id, 'device_id' => 'tablet-1', 'expires_at' => now()->subMinute()]);
    expect(renameFrom($this, $this->host, $this->session, 'phone-2', 'Hold lapsed')['status'])->toBe('applied');
    $this->actingAs($this->host)->postJson('/api/v1/sync/holds', holdRequest($this->session, 'phone-2'))
        ->assertOk()->assertJsonPath('data.status', 'taken');
});

test('giving the hold up frees the event', function (): void {
    $this->actingAs($this->host)->postJson('/api/v1/sync/holds', holdRequest($this->session, 'tablet-1'))->assertOk();
    $this->actingAs($this->host)->deleteJson('/api/v1/sync/holds', holdRequest($this->session, 'tablet-1'))
        ->assertOk()->assertJsonPath('data.hold', null);
    expect(renameFrom($this, $this->host, $this->session, 'phone-2', 'After release')['status'])->toBe('applied');
});

test("a player's own sign-up is never stopped by the host's hold", function (): void {
    OfflineEventHold::factory()->create(['event_id' => $this->session->id, 'user_id' => $this->host->id, 'device_id' => 'tablet-1']);
    $player = User::factory()->create(['account_status' => 'active']);

    $result = $this->actingAs($player)->postJson('/api/v1/sync/push', [
        'device_id' => 'player-phone',
        'operations' => [[
            'id' => 'op-join', 'idempotency_key' => 'idem-join', 'entity_type' => 'open_play_participant',
            'entity_id' => 'tmp_join', 'operation' => 'CREATE', 'payload' => ['session_id' => (string) $this->session->id],
        ]],
    ])->assertOk()->json('data.results.0');

    expect($result['error_code'] ?? null)->not->toBe('held_by_other_device');
});
