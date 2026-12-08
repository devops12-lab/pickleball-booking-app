<?php

use App\Models\AuditLog;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $this->club = Tenant::create([
        'name' => 'Metro Pickleball Club',
        'slug' => 'metro-pickleball',
        'business_email' => 'metro@courtflex.test',
        'status' => 'active',
    ]);

    $this->owner = User::create([
        'name' => 'Olivia Owner',
        'email' => 'owner@metro.test',
        'password' => Hash::make('Password123!'),
        'account_status' => 'active',
    ]);
    $this->staff = User::create([
        'name' => 'Sam Staff',
        'email' => 'sam@metro.test',
        'password' => Hash::make('Password123!'),
        'account_status' => 'active',
    ]);

    TenantUser::create([
        'tenant_id' => $this->club->id,
        'user_id' => $this->owner->id,
        'role_id' => Role::where('name', 'owner')->firstOrFail()->id,
        'status' => 'active',
    ]);
    $this->staffMembership = TenantUser::create([
        'tenant_id' => $this->club->id,
        'user_id' => $this->staff->id,
        'role_id' => Role::where('name', 'staff')->firstOrFail()->id,
        'status' => 'active',
    ]);

    $platform = Tenant::create([
        'name' => 'CourtFlex Platform System',
        'slug' => 'platform-admin',
        'business_email' => 'admin@courtflex.test',
        'status' => 'active',
    ]);
    $this->admin = User::create([
        'name' => 'Administrator',
        'email' => 'admin@courtflex.test',
        'password' => Hash::make('Password123!'),
        'account_status' => 'active',
    ]);
    TenantUser::create([
        'tenant_id' => $platform->id,
        'user_id' => $this->admin->id,
        'role_id' => Role::where('name', 'admin')->firstOrFail()->id,
        'status' => 'active',
    ]);
});

test('the audit log shows actions from every role with the role that made them', function (): void {
    AuditLog::create([
        'tenant_id' => $this->club->id,
        'user_id' => $this->owner->id,
        'action' => 'subscription.plan_selected',
        'entity_type' => 'venue',
        'entity_id' => $this->club->id,
        'new_values' => [
            'summary' => 'Metro Pickleball Club chose the Pro plan',
            'name' => 'Metro Pickleball Club',
        ],
    ]);
    AuditLog::create([
        'tenant_id' => $this->club->id,
        'user_id' => $this->staff->id,
        'action' => 'user.role_changed',
        'entity_type' => 'user',
        'entity_id' => $this->staff->id,
        'new_values' => [
            'summary' => "Changed Sam Staff's venue role from Staff to Manager",
            'name' => 'Sam Staff',
        ],
    ]);

    $this->actingAs($this->admin)
        ->getJson('/api/v1/admin/audit-logs')
        ->assertOk()
        ->assertJsonCount(2, 'data.entries')
        ->assertJsonPath('data.entries.0.actor.name', 'Sam Staff')
        ->assertJsonPath('data.entries.0.actor.role', 'Staff')
        ->assertJsonPath('data.entries.1.actor.name', 'Olivia Owner')
        ->assertJsonPath('data.entries.1.actor.role', 'Owner')
        ->assertJsonPath('data.entries.1.action', 'subscription.plan_selected');

    $this->actingAs($this->admin)
        ->getJson('/api/v1/admin/audit-logs?type=user&q=role_changed')
        ->assertOk()
        ->assertJsonCount(1, 'data.entries')
        ->assertJsonPath('data.entries.0.action', 'user.role_changed');
});

test('sign-ins from other roles are recorded', function (): void {
    $this->withHeader('referer', 'http://localhost:5174')
        ->postJson('/api/v1/auth/login', [
            'email' => $this->owner->email,
            'password' => 'Password123!',
        ])->assertOk();

    $this->assertDatabaseHas('audit_logs', [
        'action' => 'auth.success',
        'user_id' => $this->owner->id,
    ]);

    $this->withHeader('referer', 'http://localhost:5174')
        ->postJson('/api/v1/auth/login', [
            'email' => $this->staff->email,
            'password' => 'WrongPassword!',
        ])->assertUnprocessable();

    $this->assertDatabaseHas('audit_logs', [
        'action' => 'auth.failed',
        'user_id' => $this->staff->id,
    ]);
});

test('access entries show the role and the attempted account', function (): void {
    AuditLog::create([
        'user_id' => $this->owner->id,
        'action' => 'auth.success',
        'entity_type' => 'system',
        'new_values' => ['role' => 'owner'],
    ]);
    AuditLog::create([
        'user_id' => $this->staff->id,
        'action' => 'auth.failed',
        'entity_type' => 'system',
        'old_values' => ['email' => 'sam@metro.test'],
    ]);

    $this->actingAs($this->admin)
        ->getJson('/api/v1/admin/audit-logs?type=access')
        ->assertOk()
        ->assertJsonCount(2, 'data.entries')
        ->assertJsonPath('data.entries.0.action', 'auth.failed')
        ->assertJsonPath('data.entries.0.summary', 'Failed sign-in for sam@metro.test')
        ->assertJsonPath('data.entries.0.actor.role', 'Staff')
        ->assertJsonPath('data.entries.1.action', 'auth.success')
        ->assertJsonPath('data.entries.1.summary', 'Signed in as Owner')
        ->assertJsonPath('data.entries.1.actor.role', 'Owner')
        ->assertJsonPath('data.entries.1.target.type', 'access');
});

test('changing a staff role is written to the audit log', function (): void {
    $this->actingAs($this->owner)
        ->patchJson("/api/v1/clubs/{$this->club->id}/staff/{$this->staffMembership->id}", [
            'role_key' => 'manager',
        ])
        ->assertOk();

    $this->assertDatabaseHas('audit_logs', [
        'action' => 'user.role_changed',
        'user_id' => $this->owner->id,
        'entity_type' => 'user',
        'entity_id' => $this->staff->id,
    ]);

    $this->actingAs($this->admin)
        ->getJson('/api/v1/admin/audit-logs?type=user')
        ->assertOk()
        ->assertJsonPath('data.entries.0.action', 'user.role_changed')
        ->assertJsonPath(
            'data.entries.0.summary',
            "Changed Sam Staff's staff role from Frontdesk to Manager",
        )
        ->assertJsonPath('data.entries.0.actor.role', 'Owner');
});

test('updating rating rules writes an audit log without a TypeError', function (): void {
    $this->actingAs($this->admin)
        ->putJson('/api/v1/admin/rating-rules', [
            'initial' => 1250,
            'provisional_matches' => 10,
            'k_provisional' => 40,
            'k_established' => 20,
        ])
        ->assertOk()
        ->assertJsonPath('data.initial', 1250);

    $this->assertDatabaseHas('audit_logs', [
        'action' => 'rating.rules_changed',
        'entity_type' => 'settings',
        'entity_id' => 0,
    ]);
});
