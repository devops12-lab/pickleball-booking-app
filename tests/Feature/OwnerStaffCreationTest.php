<?php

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

    TenantUser::create([
        'tenant_id' => $this->club->id,
        'user_id' => $this->staff->id,
        'role_id' => Role::where('name', 'staff')->firstOrFail()->id,
        'status' => 'active',
    ]);
});

test('the owner creates an active front desk account with the password they set', function (): void {
    $this->actingAs($this->owner)
        ->postJson("/api/v1/clubs/{$this->club->id}/staff", [
            'name' => 'Ana Front Desk',
            'email' => 'ana@metro.test',
            'password' => 'Password123!',
        ])
        ->assertCreated()
        ->assertJsonPath('data.user.name', 'Ana Front Desk')
        ->assertJsonPath('data.role_key', 'staff')
        ->assertJsonPath('data.staff_role', 'frontdesk')
        ->assertJsonPath('data.status', 'active');

    $user = User::where('email', 'ana@metro.test')->firstOrFail();

    expect(Hash::check('Password123!', $user->password))->toBeTrue()
        ->and($user->email_verified_at)->not->toBeNull()
        ->and($user->account_status)->toBe('active');

    $membership = TenantUser::where('tenant_id', $this->club->id)
        ->where('user_id', $user->id)
        ->with('role')
        ->firstOrFail();

    expect($membership->status)->toBe('active')
        ->and($membership->role->name)->toBe('staff');
});

test('only the owner can create staff accounts', function (): void {
    $this->actingAs($this->staff)
        ->postJson("/api/v1/clubs/{$this->club->id}/staff", [
            'name' => 'Ana Front Desk',
            'email' => 'ana@metro.test',
            'password' => 'Password123!',
        ])
        ->assertForbidden();
});

test('an existing CourtFlex email is not reused for a staff account', function (): void {
    $this->actingAs($this->owner)
        ->postJson("/api/v1/clubs/{$this->club->id}/staff", [
            'name' => 'Sam Again',
            'email' => 'sam@metro.test',
            'password' => 'Password123!',
        ])
        ->assertUnprocessable()
        ->assertJsonPath('errors.email.0', 'This email already has a CourtFlex account.');
});
