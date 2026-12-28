<?php

use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\PlatformAdminSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->seed(PlatformAdminSeeder::class);

    $this->artisan('sysadmin:create', [
        '--name' => 'Panel Sysadmin',
        '--email' => 'panel.sysadmin@courtflex.test',
        '--password' => 'Password123!',
        '--no-interaction' => true,
    ])->assertSuccessful();

    $this->sysadmin = User::query()->where('email', 'panel.sysadmin@courtflex.test')->firstOrFail();
    $this->actingAs($this->sysadmin, 'sysadmin');

    $this->venue = Tenant::factory()->create(['name' => 'Smash Court Venue']);
});

describe('user listing', function (): void {
    test('panel lists users with roles, venues, and pagination', function (): void {
        $owner = User::factory()->create(['name' => 'Vera Owner', 'account_status' => 'active']);
        $ownerRole = Role::query()->where('name', 'owner')->firstOrFail();
        $owner->tenantUsers()->create([
            'tenant_id' => $this->venue->id,
            'role_id' => $ownerRole->id,
            'status' => 'active',
        ]);

        $response = $this->getJson('/sysadmin/panel/api/users')
            ->assertOk()
            ->assertJsonPath('success', true);

        $items = $response->json('data.items');
        expect(count($items))->toBeGreaterThanOrEqual(2);

        $row = collect($items)->firstWhere('email', $owner->email);
        expect($row['roles'])->toContain('owner')
            ->and($row['memberships'][0]['tenant_name'])->toBe('Smash Court Venue')
            ->and($row['status'])->toBe('active');
    });

    test('search and role filters narrow the list', function (): void {
        User::factory()->create(['name' => 'Nina Needle', 'email' => 'nina@courtflex.test']);

        $this->getJson('/sysadmin/panel/api/users?search=nina')
            ->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.email', 'nina@courtflex.test');

        $sysadminRole = Role::query()->where('name', 'sysadmin')->firstOrFail();
        User::factory()->create(['name' => 'Second Sysadmin'])->tenantUsers()->create([
            'tenant_id' => Tenant::query()->where('slug', 'platform-admin')->firstOrFail()->id,
            'role_id' => $sysadminRole->id,
            'status' => 'active',
        ]);

        $this->getJson('/sysadmin/panel/api/users?role=sysadmin')
            ->assertOk()
            ->assertJsonCount(2, 'data.items');
    });

    test('venues endpoint returns tenants for role assignment', function (): void {
        $this->getJson('/sysadmin/panel/api/users/venues')
            ->assertOk()
            ->assertJsonFragment(['name' => 'Smash Court Venue']);
    });
});

describe('user creation', function (): void {
    test('sysadmin can create an owner bound to a venue', function (): void {
        $this->postJson('/sysadmin/panel/api/users', [
            'name' => 'Oliver Owner',
            'email' => 'oliver@venue.test',
            'password' => 'Password123!',
            'role' => 'owner',
            'venue_id' => $this->venue->id,
        ])->assertCreated()
            ->assertJsonPath('data.roles.0', 'owner');

        $user = User::query()->where('email', 'oliver@venue.test')->firstOrFail();

        expect($user->email_verified_at)->not->toBeNull()
            ->and($user->hasRole('owner', $this->venue->id))->toBeTrue();
    });

    test('sysadmin can create an admin and a sysadmin without a venue', function (): void {
        $this->postJson('/sysadmin/panel/api/users', [
            'name' => 'Ada Admin',
            'email' => 'ada@courtflex.test',
            'password' => 'Password123!',
            'role' => 'admin',
        ])->assertCreated()->assertJsonPath('data.roles.0', 'admin');

        $this->postJson('/sysadmin/panel/api/users', [
            'name' => 'Sam Sysadmin',
            'email' => 'sam@courtflex.test',
            'password' => 'Password123!',
            'role' => 'sysadmin',
        ])->assertCreated()->assertJsonPath('data.roles.0', 'sysadmin');
    });

    test('venue roles require a venue', function (): void {
        $this->postJson('/sysadmin/panel/api/users', [
            'name' => 'No Venue Owner',
            'email' => 'nov@venue.test',
            'password' => 'Password123!',
            'role' => 'owner',
        ])->assertStatus(422);
    });

    test('duplicate emails are rejected and weak passwords fail validation', function (): void {
        $this->postJson('/sysadmin/panel/api/users', [
            'name' => 'Dup',
            'email' => $this->sysadmin->email,
            'password' => 'Password123!',
            'role' => 'player',
        ])->assertStatus(422);

        $this->postJson('/sysadmin/panel/api/users', [
            'name' => 'Weak',
            'email' => 'weak@courtflex.test',
            'password' => 'short',
            'role' => 'player',
        ])->assertStatus(422);
    });
});

describe('user updates', function (): void {
    test('sysadmin can update profile details and rotate a password', function (): void {
        $player = User::factory()->create();

        $this->patchJson("/sysadmin/panel/api/users/{$player->id}", [
            'name' => 'Renamed Player',
            'email' => $player->email,
            'password' => 'NewPassword123!',
        ])->assertOk()
            ->assertJsonPath('data.name', 'Renamed Player');

        expect(Hash::check('NewPassword123!', $player->fresh()->password))->toBeTrue();
    });

    test('sysadmin can change a role, moving the user to the new venue', function (): void {
        $player = User::factory()->create();

        $this->patchJson("/sysadmin/panel/api/users/{$player->id}", [
            'name' => $player->name,
            'email' => $player->email,
            'role' => 'staff',
            'venue_id' => $this->venue->id,
        ])->assertOk()
            ->assertJsonPath('data.roles.0', 'staff');

        expect($player->fresh()->hasRole('staff', $this->venue->id))->toBeTrue();
    });

    test('sysadmin cannot change their own role', function (): void {
        $this->patchJson("/sysadmin/panel/api/users/{$this->sysadmin->id}", [
            'name' => $this->sysadmin->name,
            'email' => $this->sysadmin->email,
            'role' => 'player',
        ])->assertStatus(422);
    });
});

describe('suspend / reactivate', function (): void {
    test('sysadmin can suspend with a reason and reactivate', function (): void {
        $player = User::factory()->create();

        $this->patchJson("/sysadmin/panel/api/users/{$player->id}/status", [
            'status' => 'suspended',
            'reason' => 'Repeated no-show abuse after warnings.',
        ])->assertOk()
            ->assertJsonPath('data.status', 'suspended');

        expect($player->fresh()->isActive())->toBeFalse();

        $this->patchJson("/sysadmin/panel/api/users/{$player->id}/status", [
            'status' => 'active',
        ])->assertOk()
            ->assertJsonPath('data.status', 'active');
    });

    test('suspension requires a reason of at least 10 characters', function (): void {
        $player = User::factory()->create();

        $this->patchJson("/sysadmin/panel/api/users/{$player->id}/status", [
            'status' => 'suspended',
            'reason' => 'nope',
        ])->assertStatus(422);
    });

    test('sysadmin accounts cannot be suspended', function (): void {
        $secondSysadmin = User::factory()->create();
        $sysadminRole = Role::query()->where('name', 'sysadmin')->firstOrFail();
        $secondSysadmin->tenantUsers()->create([
            'tenant_id' => Tenant::query()->where('slug', 'platform-admin')->firstOrFail()->id,
            'role_id' => $sysadminRole->id,
            'status' => 'active',
        ]);

        $this->patchJson("/sysadmin/panel/api/users/{$secondSysadmin->id}/status", [
            'status' => 'suspended',
            'reason' => 'This should never be allowed to pass.',
        ])->assertStatus(409);
    });
});

describe('user deletion', function (): void {
    test('sysadmin can soft-delete a user account', function (): void {
        $player = User::factory()->create(['name' => 'Doomed Player']);

        $this->deleteJson("/sysadmin/panel/api/users/{$player->id}")
            ->assertOk()
            ->assertJsonPath('data.deleted', true);

        $player->refresh();

        expect($player->account_status)->toBe('deleted')
            ->and($player->getRawOriginal('name'))->toBe('Deleted account')
            ->and($player->email)->toContain('courtflex.invalid');
    });

    test('deleted users disappear from the list', function (): void {
        $player = User::factory()->create(['name' => 'Gone Soon']);
        $this->deleteJson("/sysadmin/panel/api/users/{$player->id}")->assertOk();

        $this->getJson('/sysadmin/panel/api/users?search='.urlencode($player->email))
            ->assertOk()
            ->assertJsonCount(0, 'data.items');
    });

    test('sysadmin cannot delete themselves or other sysadmins', function (): void {
        $this->deleteJson("/sysadmin/panel/api/users/{$this->sysadmin->id}")
            ->assertStatus(409);

        $secondSysadmin = User::factory()->create();
        $sysadminRole = Role::query()->where('name', 'sysadmin')->firstOrFail();
        $secondSysadmin->tenantUsers()->create([
            'tenant_id' => Tenant::query()->where('slug', 'platform-admin')->firstOrFail()->id,
            'role_id' => $sysadminRole->id,
            'status' => 'active',
        ]);

        $this->deleteJson("/sysadmin/panel/api/users/{$secondSysadmin->id}")
            ->assertStatus(409);
    });
});

describe('panel page', function (): void {
    test('panel renders the Users tab and new log types', function (): void {
        $this->get('/sysadmin/panel')
            ->assertOk()
            ->assertSee('User Management')
            ->assertSee('App Errors')
            ->assertSee('Snapshot History')
            ->assertSee('Recent Restores');
    });
});
