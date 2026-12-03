<?php

use App\Models\Role;
use App\Models\StaffInvitation;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\TenantSubscription;
use App\Models\TenantUser;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $this->ownerRole = Role::where('name', 'owner')->firstOrFail();
    $this->staffRole = Role::where('name', 'staff')->firstOrFail();

    $this->tenant = Tenant::create([
        'name' => 'Metro Pickleball Club',
        'slug' => 'metro-pickleball',
        'business_email' => 'metro@courtflex.test',
        'status' => 'active',
    ]);

    $this->owner = User::create([
        'name' => 'Owner Alice',
        'email' => 'alice@metro.test',
        'password' => Hash::make('Password123!'),
        'account_status' => 'active',
    ]);
    TenantUser::create([
        'tenant_id' => $this->tenant->id,
        'user_id' => $this->owner->id,
        'role_id' => $this->ownerRole->id,
        'status' => 'active',
    ]);

    // Adding staff is a paid-plan entitlement, so the venue needs an active plan.
    $plan = SubscriptionPlan::create([
        'name' => 'Test Plan',
        'slug' => 'test-plan',
        'price' => 1499.00,
        'billing_interval' => 'monthly',
        'max_courts' => 4,
        'max_staff' => 3,
        'features' => ['court_booking'],
        'is_active' => true,
    ]);
    TenantSubscription::create([
        'tenant_id' => $this->tenant->id,
        'subscription_plan_id' => $plan->id,
        'status' => 'active',
        'starts_at' => now()->subMonth(),
    ]);
});

test('staff has no self-registration route', function (): void {
    $this->postJson('/api/v1/staff/auth/register', [
        'name' => 'Rogue Staff',
        'email' => 'rogue@example.com',
        'password' => 'Password123!',
    ])->assertNotFound();
});

test('staff can only be created by an owner', function (): void {
    $this->actingAs($this->owner)
        ->withHeader('X-Tenant-ID', (string) $this->tenant->id)
        ->postJson('/api/v1/owners/staff', [
            'name' => 'Staff Bob',
            'email' => 'bob@metro.test',
            'phone' => '09171234567',
            'role' => 'staff',
        ])
        ->assertCreated();

    $this->assertDatabaseHas('users', ['email' => 'bob@metro.test']);
    $this->assertDatabaseHas('tenant_users', [
        'tenant_id' => $this->tenant->id,
        'role_id' => $this->staffRole->id,
    ]);
});

test('staff can login after owner creates them', function (): void {
    $staff = User::create([
        'name' => 'Staff Bob',
        'email' => 'bob@metro.test',
        'password' => Hash::make('Password123!'),
        'account_status' => 'active',
    ]);
    TenantUser::create([
        'tenant_id' => $this->tenant->id,
        'user_id' => $staff->id,
        'role_id' => $this->staffRole->id,
        'status' => 'active',
    ]);

    $this->postJson('/api/v1/staff/auth/login', [
        'email' => 'bob@metro.test',
        'password' => 'Password123!',
        'tenant_id' => $this->tenant->id,
    ])
        ->assertOk()
        ->assertJsonStructure(['data' => ['token']]);
});

test('staff can accept invitation with token', function (): void {
    $token = Str::random(64);

    StaffInvitation::create([
        'tenant_id' => $this->tenant->id,
        'invited_by' => $this->owner->id,
        'email' => 'carol@metro.test',
        'role_id' => $this->staffRole->id,
        'token' => $token,
        'status' => 'pending',
        'expires_at' => now()->addDays(7),
    ]);

    $this->postJson('/api/v1/staff/auth/accept-invitation', [
        'token' => $token,
        'name' => 'Staff Carol',
        'password' => 'Password123!',
        'password_confirmation' => 'Password123!',
    ])
        ->assertCreated()
        ->assertJsonStructure(['data' => ['token']]);

    $this->assertDatabaseHas('users', ['email' => 'carol@metro.test']);
});

test('a player cannot self-register as staff', function (): void {
    $player = User::create([
        'name' => 'Pia Player',
        'email' => 'pia@courtflex.test',
        'password' => Hash::make('Password123!'),
        'account_status' => 'active',
    ]);

    // No register endpoint exists for staff
    $this->postJson('/api/v1/staff/auth/register', [
        'name' => 'Pia Player',
        'email' => 'pia@courtflex.test',
        'password' => 'Password123!',
    ])->assertNotFound();

    // Player cannot access staff management
    $this->actingAs($player)
        ->withHeader('X-Tenant-ID', (string) $this->tenant->id)
        ->postJson('/api/v1/owners/staff', [
            'name' => 'Self Staff',
            'email' => 'pia@courtflex.test',
            'role' => 'staff',
        ])
        ->assertForbidden();
});
