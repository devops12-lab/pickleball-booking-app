<?php

use App\Models\Court;
use App\Models\Facility;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\Tournament;
use App\Models\User;
use Database\Seeders\DemoUsersSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\SampleLargeTournamentsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('starts 100-player singles and doubles tournaments cleanly with sync tracking enabled', function (): void {
    config([
        'sync.enabled' => true,
        'sync.tracking_enabled' => true,
    ]);

    $this->seed(RolesAndPermissionsSeeder::class);

    $tenant = Tenant::query()->create([
        'name' => 'Grand Arena',
        'slug' => 'grand-arena',
        'business_email' => 'arena@courtflex.test',
        'status' => 'active',
    ]);

    $facility = Facility::query()->create([
        'tenant_id' => $tenant->id,
        'name' => 'Main Courts',
        'slug' => 'main-courts',
        'address' => '1 Arena Way',
        'city' => 'Cebu',
        'is_active' => true,
    ]);

    Court::query()->create([
        'tenant_id' => $tenant->id,
        'facility_id' => $facility->id,
        'name' => 'Court 1',
        'surface_type' => 'acrylic',
        'hourly_rate' => '400.00',
        'is_active' => true,
    ]);

    $organizer = User::factory()->create([
        'email' => 'organizer@courtflex.test',
        'account_status' => 'active',
        'password' => bcrypt(DemoUsersSeeder::DEMO_PASSWORD),
    ]);
    $organizerRole = Role::query()->where('name', 'organizer')->firstOrFail();
    TenantUser::query()->create([
        'tenant_id' => $tenant->id,
        'user_id' => $organizer->id,
        'role_id' => $organizerRole->id,
        'status' => 'active',
    ]);

    $this->seed(SampleLargeTournamentsSeeder::class);

    $singles = Tournament::query()->with('organizer')->where('slug', 'courtflex-grand-singles-open-100')->firstOrFail();
    $doubles = Tournament::query()->where('slug', 'courtflex-grand-doubles-classic-100')->firstOrFail();
    $actor = $singles->organizer;

    $startSingles = $this->actingAs($actor, 'sanctum')
        ->postJson("/api/v1/tournaments/{$singles->id}/start");

    $startSingles->assertOk()
        ->assertJsonPath('data.status', 'in_progress');

    expect($singles->fresh()->matches()->count())->toBe(127);

    $startDoubles = $this->actingAs($actor, 'sanctum')
        ->postJson("/api/v1/tournaments/{$doubles->id}/start");

    $startDoubles->assertOk()
        ->assertJsonPath('data.status', 'in_progress');

    expect($doubles->fresh()->matches()->count())->toBe(63);
});
