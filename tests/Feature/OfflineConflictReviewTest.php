<?php

use App\Models\AuditLog;
use App\Models\Booking;
use App\Models\Court;
use App\Models\OpenPlaySession;
use App\Models\Payment;
use App\Models\Role;
use App\Models\SyncConflict;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use App\Models\VenueProfile;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

use function Pest\Laravel\travelTo;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    travelTo(Carbon::parse('2026-12-01 08:00:00', 'Asia/Manila'));
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->venue = Tenant::factory()->create(['status' => 'active']);
    VenueProfile::query()->updateOrCreate(['tenant_id' => $this->venue->id], ['status' => 'active', 'timezone' => 'Asia/Manila', 'settings' => []]);
    $this->court = Court::factory()->create(['tenant_id' => $this->venue->id, 'is_active' => true, 'hourly_rate' => 400]);
    $this->desk = User::factory()->create(['account_status' => 'active', 'name' => 'Dana Desk']);
    $this->owner = User::factory()->create(['account_status' => 'active']);
    foreach ([[$this->desk, 'staff', 'frontdesk'], [$this->owner, 'owner', null]] as [$user, $role, $staffRole]) {
        TenantUser::query()->create([
            'tenant_id' => $this->venue->id, 'user_id' => $user->id, 'status' => 'active', 'staff_role' => $staffRole,
            'role_id' => Role::query()->where('name', $role)->firstOrFail()->id,
        ]);
    }
    // Someone booked 10:00 to 11:00 online while the desk was offline.
    $this->taken = Booking::factory()->create([
        'tenant_id' => $this->venue->id, 'court_id' => $this->court->id, 'status' => 'confirmed',
        'starts_at' => Carbon::parse('2026-12-01 10:00', 'Asia/Manila')->utc(),
        'ends_at' => Carbon::parse('2026-12-01 11:00', 'Asia/Manila')->utc(),
    ]);
    // The desk's offline walk-in for that hour, and the cash taken for it.
    $this->actingAs($this->desk)->postJson('/api/v1/sync/push', [
        'device_id' => 'desk-tablet',
        'operations' => [
            [
                'id' => 'op-walk', 'idempotency_key' => 'walk-1', 'entity_type' => 'desk', 'entity_id' => 'tmp_bk_1', 'client_temp_id' => 'tmp_bk_1', 'operation' => 'UPDATE',
                'payload' => ['club_id' => (string) $this->venue->id, 'kind' => 'walk_in', 'body' => [
                    'court_id' => $this->court->id, 'guest_name' => 'Late Guest',
                    'starts_at' => '2026-12-01T10:00:00+08:00', 'ends_at' => '2026-12-01T11:00:00+08:00',
                ]],
            ],
            [
                'id' => 'op-cash', 'idempotency_key' => 'cash-1', 'entity_type' => 'desk', 'entity_id' => 'tmp_bk_1', 'operation' => 'UPDATE', 'depends_on_operation_id' => 'op-walk',
                'payload' => ['club_id' => (string) $this->venue->id, 'kind' => 'cash_payment', 'booking_id' => 'tmp_bk_1', 'body' => ['amount' => '400', 'idempotency_key' => 'cash-1']],
            ],
        ],
    ])->assertOk();
    $this->conflict = SyncConflict::query()->sole();
});

test('the venue sees what happened, who did it, on which device, and the cash waiting on it', function (): void {
    $view = $this->actingAs($this->owner)->getJson('/api/v1/sync/conflicts')->assertOk()->json('data.conflicts.0');

    expect($view)
        ->summary->toBe('Walk-in booking for Late Guest')
        ->reason->toBe('slot_taken')
        ->made_by->toBe(['id' => (string) $this->desk->id, 'name' => 'Dana Desk'])
        ->actions->toBe(['retry', 'keep_server', 'dismiss'])
        ->needs_note->toBeTrue()
        ->and($view['device']['id'])->toBe('desk-tablet')
        ->and($view['waiting'])->toHaveCount(1)
        ->and($view['waiting'][0]['summary'])->toBe('Cash payment of ₱400.00');
});

test('trying again while the time is still taken changes nothing and keeps it open', function (): void {
    $this->actingAs($this->owner)->postJson("/api/v1/sync/conflicts/{$this->conflict->id}/resolve", ['resolution' => 'retry'])
        ->assertStatus(409)->assertJsonPath('message', 'That slot is no longer available.');

    expect($this->conflict->fresh()->status)->toBe(SyncConflict::STATUS_OPEN)
        ->and(SyncConflict::query()->count())->toBe(1)
        ->and(Booking::query()->count())->toBe(1)
        ->and(AuditLog::query()->where('action', 'sync.conflict.retry_refused')->count())->toBe(1);
});

test('once the time is free, trying again books the walk-in and records its waiting cash once', function (): void {
    $this->taken->update(['status' => 'cancelled']);

    $data = $this->actingAs($this->owner)->postJson("/api/v1/sync/conflicts/{$this->conflict->id}/resolve", ['resolution' => 'retry'])
        ->assertOk()->json('data');

    $walkIn = Booking::query()->where('guest_name', 'Late Guest')->sole();
    expect($data['status'])->toBe(SyncConflict::STATUS_APPLY_LOCAL)
        ->and(collect($data['retried'])->pluck('status')->all())->toBe(['applied', 'applied'])
        ->and($data['resolved_by']['id'])->toBe((string) $this->owner->id)
        ->and(Payment::query()->where('booking_id', $walkIn->id)->sole()->amount)->toEqual('400.00')
        ->and(AuditLog::query()->where('action', 'sync.conflict.resolved')->latest('id')->first()->new_values)->toMatchArray(['resolution' => 'retry', 'applied' => 2]);

    $this->actingAs($this->owner)->postJson("/api/v1/sync/conflicts/{$this->conflict->id}/resolve", ['resolution' => 'retry'])->assertStatus(409);
    expect(Payment::query()->count())->toBe(1);
});

test('closing desk work without applying it needs a note, and it cannot be forced through', function (): void {
    $url = "/api/v1/sync/conflicts/{$this->conflict->id}/resolve";

    $this->actingAs($this->owner)->postJson($url, ['resolution' => 'apply_local'])->assertForbidden();
    $this->actingAs($this->owner)->postJson($url, ['resolution' => 'keep_server'])->assertUnprocessable()->assertJsonValidationErrors('notes');
    $this->actingAs($this->owner)->postJson($url, ['resolution' => 'keep_server', 'notes' => 'Guest moved to Court 2 and paid there'])->assertOk()
        ->assertJsonPath('data.resolution_notes', 'Guest moved to Court 2 and paid there');

    expect(AuditLog::query()->where('action', 'sync.conflict.resolved')->latest('id')->first()->new_values)
        ->toMatchArray(['resolution' => 'keep_server', 'notes' => 'Guest moved to Court 2 and paid there']);
});

test('the host of a session sees its conflicts; someone unconnected neither sees nor settles them', function (): void {
    $host = User::factory()->create(['account_status' => 'active', 'organizer_status' => 'approved']);
    $session = OpenPlaySession::factory()->create(['host_id' => $host->id, 'organizer_type' => 'personal', 'organizer_id' => $host->id]);
    $other = SyncConflict::query()->create([
        'user_id' => $this->desk->id, 'device_id' => 'desk-laptop', 'entity_type' => 'open_play_console', 'entity_id' => (string) $session->id,
        'reason' => 'held_by_other_device', 'local_version' => 1, 'server_version' => 1, 'status' => SyncConflict::STATUS_OPEN,
        'local_payload' => ['session_id' => (string) $session->id, 'kind' => 'participant', 'control' => 'rest'], 'server_payload' => [],
    ]);
    $stranger = User::factory()->create(['account_status' => 'active']);

    expect(collect($this->actingAs($host)->getJson('/api/v1/sync/conflicts')->json('data.conflicts'))->pluck('id')->all())->toBe([(string) $other->id])
        ->and($this->actingAs($stranger)->getJson('/api/v1/sync/conflicts')->json('data.conflicts'))->toBe([]);
    $this->actingAs($stranger)->postJson("/api/v1/sync/conflicts/{$other->id}/resolve", ['resolution' => 'dismiss'])->assertForbidden();
    $this->actingAs($host)->postJson("/api/v1/sync/conflicts/{$other->id}/resolve", ['resolution' => 'dismiss'])->assertOk();
});
