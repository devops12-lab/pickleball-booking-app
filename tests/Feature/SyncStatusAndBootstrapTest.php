<?php

use App\Models\Booking;
use App\Models\Club;
use App\Models\Court;
use App\Models\Facility;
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

    $this->clubA = Tenant::create([
        'name' => 'Club Alpha',
        'slug' => 'club-alpha',
        'business_email' => 'alpha@courtflex.test',
        'status' => 'active',
    ]);

    $this->clubB = Tenant::create([
        'name' => 'Club Beta',
        'slug' => 'club-beta',
        'business_email' => 'beta@courtflex.test',
        'status' => 'active',
    ]);

    $this->facilityA = Facility::create([
        'tenant_id' => $this->clubA->id,
        'name' => 'Alpha Center',
        'slug' => 'alpha-center',
        'address' => '123 Alpha St',
        'city' => 'Manila',
        'is_active' => true,
    ]);

    $this->facilityB = Facility::create([
        'tenant_id' => $this->clubB->id,
        'name' => 'Beta Center',
        'slug' => 'beta-center',
        'address' => '456 Beta St',
        'city' => 'Manila',
        'is_active' => true,
    ]);

    $this->courtA = Court::create([
        'tenant_id' => $this->clubA->id,
        'facility_id' => $this->facilityA->id,
        'name' => 'Alpha Court 1',
        'surface_type' => 'acrylic',
        'hourly_rate' => '500.00',
        'is_active' => true,
    ]);

    $this->courtB = Court::create([
        'tenant_id' => $this->clubB->id,
        'facility_id' => $this->facilityB->id,
        'name' => 'Beta Court 1',
        'surface_type' => 'acrylic',
        'hourly_rate' => '600.00',
        'is_active' => true,
    ]);

    $this->ownerA = User::create([
        'name' => 'Owner Alpha',
        'email' => 'owner-a@courtflex.test',
        'password' => Hash::make('Password123!'),
        'account_status' => 'active',
        'email_verified_at' => now(),
    ]);

    TenantUser::create([
        'tenant_id' => $this->clubA->id,
        'user_id' => $this->ownerA->id,
        'role_id' => Role::where('name', 'owner')->firstOrFail()->id,
        'status' => 'active',
    ]);

    $this->player = User::create([
        'name' => 'Player One',
        'email' => 'player1@courtflex.test',
        'password' => Hash::make('Password123!'),
        'account_status' => 'active',
        'email_verified_at' => now(),
    ]);
});

it('returns 503 when sync kill switch is disabled in production', function (): void {
    config(['sync.enabled' => false]);

    $response = $this->actingAs($this->player, 'sanctum')
        ->getJson('/api/v1/sync/status?device_id=dev-1');

    $response->assertStatus(503)
        ->assertJsonPath('success', false)
        ->assertJsonPath('errors.code.0', 'sync_disabled');
});

it('rejects unauthenticated and suspended users on sync endpoints', function (): void {
    $this->getJson('/api/v1/sync/status?device_id=dev-1')->assertStatus(401);

    $suspended = User::create([
        'name' => 'Suspended Player',
        'email' => 'suspended@courtflex.test',
        'password' => Hash::make('Password123!'),
        'account_status' => 'suspended',
    ]);

    $this->actingAs($suspended, 'sanctum')
        ->getJson('/api/v1/sync/status?device_id=dev-1')
        ->assertStatus(403);
});

it('returns sync status metadata and role-scoped bootstrap without cross-club leakage', function (): void {
    Booking::create([
        'tenant_id' => $this->clubA->id,
        'court_id' => $this->courtA->id,
        'user_id' => $this->player->id,
        'created_by' => $this->player->id,
        'booking_reference' => 'CF-ALPHA1',
        'starts_at' => now()->addDay()->setTime(10, 0),
        'ends_at' => now()->addDay()->setTime(11, 0),
        'total_amount' => '500.00',
        'status' => 'confirmed',
        'source' => 'player_app',
    ]);

    Booking::create([
        'tenant_id' => $this->clubB->id,
        'court_id' => $this->courtB->id,
        'user_id' => null,
        'created_by' => $this->ownerA->id + 999,
        'booking_reference' => 'CF-BETA99',
        'starts_at' => now()->addDay()->setTime(12, 0),
        'ends_at' => now()->addDay()->setTime(13, 0),
        'total_amount' => '600.00',
        'status' => 'confirmed',
        'source' => 'staff_walk_in',
    ]);

    $status = $this->actingAs($this->ownerA, 'sanctum')
        ->getJson('/api/v1/sync/status?device_id=owner-tablet-1');

    $status->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.available', true)
        ->assertJsonPath('data.api_version', '1.0');

    $bootstrap = $this->actingAs($this->ownerA, 'sanctum')
        ->getJson('/api/v1/sync/bootstrap?device_id=owner-tablet-1&platform=web');

    $bootstrap->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonCount(1, 'data.datasets.bookings')
        ->assertJsonPath('data.datasets.bookings.0.booking_reference', 'CF-ALPHA1');

    // Verify Club Beta booking was NOT leaked to Owner Alpha
    $refs = collect($bootstrap->json('data.datasets.bookings'))->pluck('booking_reference')->all();
    expect($refs)->not->toContain('CF-BETA99');
});

test('bootstrap gives a player the club they started and leaves out clubs they have no part in', function (): void {
    $creator = User::factory()->create(['account_status' => 'active']);
    $club = Club::factory()->create(['creator_id' => $creator->id, 'status' => 'active', 'max_members' => 50]);
    Club::factory()->create(['creator_id' => User::factory(), 'status' => 'active', 'max_members' => 50]);

    $this->actingAs($creator, 'sanctum')
        ->getJson('/api/v1/sync/bootstrap?device_id=player-phone-1&platform=web')
        ->assertOk()
        ->assertJsonCount(1, 'data.datasets.community_clubs')
        ->assertJsonPath('data.datasets.community_clubs.0.id', (string) $club->id)
        ->assertJsonPath('data.datasets.community_clubs.0.created_by', (string) $creator->id);
});
