<?php

use App\Models\Role;
use App\Models\SyncConflict;
use App\Models\SyncDevice;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
});

test('devices report their unsent work, and Admins see it with the day\'s outcomes and open conflicts', function (): void {
    $desk = User::factory()->create(['account_status' => 'active', 'name' => 'Dana Desk']);
    $this->actingAs($desk)->getJson('/api/v1/sync/status?device_id=desk-tablet&pending=3&failed=1&conflicts=0')->assertOk();
    $this->actingAs($desk)->postJson('/api/v1/sync/push', [
        'device_id' => 'desk-tablet',
        'operations' => [[
            'id' => 'op-1', 'idempotency_key' => 'k-1', 'entity_type' => 'desk', 'entity_id' => '1', 'operation' => 'UPDATE',
            'payload' => ['club_id' => '999999', 'kind' => 'cash_payment'],
        ]],
    ])->assertOk();
    SyncConflict::query()->create([
        'user_id' => $desk->id, 'device_id' => 'desk-tablet', 'entity_type' => 'desk', 'entity_id' => '1', 'reason' => 'slot_taken',
        'local_version' => 1, 'server_version' => 1, 'local_payload' => [], 'server_payload' => [], 'status' => SyncConflict::STATUS_OPEN,
    ]);
    $admin = User::factory()->create(['account_status' => 'active']);
    TenantUser::query()->create([
        'tenant_id' => Tenant::factory()->create(['slug' => 'platform-admin'])->id,
        'user_id' => $admin->id,
        'role_id' => Role::query()->where('name', 'admin')->firstOrFail()->id,
        'status' => 'active',
    ]);

    $data = $this->actingAs($admin)->getJson('/api/v1/admin/sync-health')->assertOk()->json('data');

    expect(SyncDevice::query()->where('device_id', 'desk-tablet')->sole())->pending_count->toBe(3)->failed_count->toBe(1)
        ->and($data['operations']['by_status'])->toBe(['rejected' => 1])
        ->and($data['open_conflicts']['by_reason'][0])->toMatchArray(['reason' => 'slot_taken', 'total' => 1])
        ->and($data['devices_with_unsent_work'][0])->toMatchArray(['device_id' => 'desk-tablet', 'pending' => 3, 'failed' => 1, 'stale' => false])
        ->and($data['devices_with_unsent_work'][0]['user']['name'])->toBe('Dana Desk');
});

test('only Admins can see sync health', function (): void {
    $this->actingAs(User::factory()->create(['account_status' => 'active']))->getJson('/api/v1/admin/sync-health')->assertForbidden();
});
