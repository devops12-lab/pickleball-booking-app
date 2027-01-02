<?php

use App\Models\Club;
use App\Models\ClubMember;
use App\Models\ErrorLog;
use App\Models\PlayerProfile;
use App\Models\Role;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\TenantSubscription;
use App\Models\TenantUser;
use App\Models\User;
use App\Support\Compat\MePayload;
use Database\Seeders\PlatformAdminSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->seed(PlatformAdminSeeder::class);

    $this->tenant = Tenant::create([
        'name' => 'Metro Courts',
        'slug' => 'metro-courts',
        'business_email' => 'metro@courtflex.test',
        'status' => 'active',
    ]);

    // Adding staff needs a plan with room for them.
    TenantSubscription::create([
        'tenant_id' => $this->tenant->id,
        'subscription_plan_id' => SubscriptionPlan::create([
            'name' => 'Metro Plan',
            'slug' => 'metro-plan',
            'price' => 1499,
            'billing_interval' => 'monthly',
            'max_courts' => 4,
            'max_staff' => 10,
            'features' => ['court_booking'],
            'is_active' => true,
        ])->id,
        'status' => 'active',
        'starts_at' => now()->subMonth(),
    ]);

    $ownerRole = Role::where('name', 'owner')->firstOrFail();
    $staffRole = Role::where('name', 'staff')->firstOrFail();
    $organizerRole = Role::where('name', 'organizer')->firstOrFail();

    $this->player = User::create([
        'name' => 'Player Pete',
        'email' => 'player@courtflex.test',
        'password' => Hash::make('Password123!'),
        'account_status' => 'active',
        'email_verified_at' => now(),
    ]);
    PlayerProfile::create([
        'user_id' => $this->player->id,
        'display_name' => 'Player Pete',
        'skill_level' => 'intermediate',
        'visibility' => 'public',
    ]);

    $this->owner = User::create([
        'name' => 'Owner Olivia',
        'email' => 'owner@courtflex.test',
        'password' => Hash::make('Password123!'),
        'account_status' => 'active',
        'email_verified_at' => now(),
    ]);
    TenantUser::create([
        'tenant_id' => $this->tenant->id,
        'user_id' => $this->owner->id,
        'role_id' => $ownerRole->id,
        'status' => 'active',
    ]);

    $this->staff = User::create([
        'name' => 'Staff Sam',
        'email' => 'staff@courtflex.test',
        'password' => Hash::make('Password123!'),
        'account_status' => 'active',
        'email_verified_at' => now(),
    ]);
    TenantUser::create([
        'tenant_id' => $this->tenant->id,
        'user_id' => $this->staff->id,
        'role_id' => $staffRole->id,
        'staff_role' => 'frontdesk',
        'status' => 'active',
    ]);

    $this->organizer = User::create([
        'name' => 'Organizer Oscar',
        'email' => 'organizer@courtflex.test',
        'password' => Hash::make('Password123!'),
        'account_status' => 'active',
        'email_verified_at' => now(),
        'organizer_status' => 'approved',
        'organizer_approved_at' => now(),
    ]);
    TenantUser::create([
        'tenant_id' => $this->tenant->id,
        'user_id' => $this->organizer->id,
        'role_id' => $organizerRole->id,
        'status' => 'active',
    ]);

    $this->admin = createSystemAdmin();
    $this->sysadmin = createSysadmin();

    $this->actors = [
        'player' => $this->player,
        'owner' => $this->owner,
        'staff' => $this->staff,
        'organizer' => $this->organizer,
        'admin' => $this->admin,
        'sysadmin' => $this->sysadmin,
    ];
});

test('seeded roles use the 6 canonical slugs matching their role names', function (): void {
    $roles = Role::query()->pluck('label', 'name')->all();

    expect($roles)->toBe([
        'admin' => 'Admin',
        'sysadmin' => 'System Admin',
        'owner' => 'Owner',
        'staff' => 'Staff',
        'player' => 'Player',
        'organizer' => 'Organizer',
    ]);
});

test('every role-prefixed dashboard endpoint strictly allows only its own role (6x6 matrix)', function (): void {
    $endpoints = [
        'player' => ['/api/v1/players/dashboard', []],
        'owner' => ['/api/v1/owners/dashboard', ['X-Tenant-ID' => (string) $this->tenant->id]],
        'staff' => ['/api/v1/staff/dashboard', ['X-Tenant-ID' => (string) $this->tenant->id]],
        'organizer' => ['/api/v1/organizers/dashboard', []],
        'admin' => ['/api/v1/admin/dashboard', []],
        'sysadmin' => ['/api/v1/sysadmin/dashboard', []],
    ];

    foreach ($endpoints as $expectedRole => [$url, $headers]) {
        foreach ($this->actors as $actorRole => $user) {
            $response = $this->actingAs($user)
                ->withHeaders($headers)
                ->getJson($url);

            if ($actorRole === $expectedRole) {
                $response->assertOk()->assertJsonPath('success', true);
            } else {
                $response->assertForbidden()->assertJsonPath('success', false);
            }
        }
    }
});

test('every role-prefixed auth login and /auth/me strictly allows only its own role (6x6 matrix)', function (): void {
    $portals = [
        'player' => '/api/v1/players/auth',
        'owner' => '/api/v1/owners/auth',
        'staff' => '/api/v1/staff/auth',
        'organizer' => '/api/v1/organizers/auth',
        'admin' => '/api/v1/admin/auth',
        'sysadmin' => '/api/v1/sysadmin/auth',
    ];

    foreach ($portals as $portalRole => $prefix) {
        foreach ($this->actors as $actorRole => $user) {
            $loginResponse = $this->postJson("{$prefix}/login", [
                'email' => $user->email,
                'password' => 'Password123!',
            ]);

            $meResponse = $this->actingAs($user)->getJson("{$prefix}/me");

            if ($actorRole === $portalRole) {
                $loginResponse->assertOk()
                    ->assertJsonPath('data.user.active_role', $portalRole);

                $meResponse->assertOk()
                    ->assertJsonPath('data.user.active_role', $portalRole);
            } else {
                $loginResponse->assertForbidden();
                $meResponse->assertForbidden();
            }
        }
    }
});

test('compat player-only endpoints reject all non-player roles', function (): void {
    $playerEndpoints = [
        '/api/v1/player/home',
        '/api/v1/player/profile',
        '/api/v1/player/clubs',
    ];

    foreach ($playerEndpoints as $url) {
        $this->actingAs($this->player)->getJson($url)->assertOk();

        foreach (['owner', 'staff', 'organizer', 'admin', 'sysadmin'] as $role) {
            $this->actingAs($this->actors[$role])->getJson($url)->assertForbidden();
        }
    }
});

test('players and organizers have their own court bookings but venue and platform accounts do not', function (): void {
    foreach (['player' => $this->player, 'organizer' => $this->organizer] as $user) {
        $this->actingAs($user)->getJson('/api/v1/player/bookings')->assertOk();
    }

    foreach (['owner', 'staff', 'admin', 'sysadmin'] as $role) {
        $this->actingAs($this->actors[$role])->getJson('/api/v1/player/bookings')->assertForbidden();
    }
});

test('compat organizer-only endpoints reject all non-organizer roles', function (): void {
    $organizerEndpoints = [
        '/api/v1/organizer/payment-methods',
        '/api/v1/organizer/payment-reviews',
    ];

    foreach ($organizerEndpoints as $url) {
        $this->actingAs($this->organizer)->getJson($url)->assertOk();

        foreach (['player', 'owner', 'staff', 'admin', 'sysadmin'] as $role) {
            $this->actingAs($this->actors[$role])->getJson($url)->assertForbidden();
        }
    }
});

test('compat venue owner-only routes reject staff, player, organizer, admin, and sysadmin', function (): void {
    $clubId = $this->tenant->id;

    // Owner succeeds on owner-only endpoints
    $this->actingAs($this->owner)->getJson("/api/v1/clubs/{$clubId}/staff")->assertOk();
    $this->actingAs($this->owner)->getJson("/api/v1/clubs/{$clubId}/subscription/plans")->assertOk();
    $this->actingAs($this->owner)->getJson("/api/v1/clubs/{$clubId}/reports/daily?date=2026-12-07")->assertOk();
    $this->actingAs($this->owner)->patchJson("/api/v1/clubs/{$clubId}", ['tagline' => 'Owner updated'])->assertOk();

    // Staff and all other roles are rejected
    foreach (['staff', 'player', 'organizer', 'admin', 'sysadmin'] as $role) {
        $actor = $this->actors[$role];

        $this->actingAs($actor)->getJson("/api/v1/clubs/{$clubId}/staff")->assertForbidden();
        $this->actingAs($actor)->getJson("/api/v1/clubs/{$clubId}/subscription")->assertForbidden();
        $this->actingAs($actor)->getJson("/api/v1/clubs/{$clubId}/reports/daily?date=2026-12-07")->assertForbidden();
        $this->actingAs($actor)->patchJson("/api/v1/clubs/{$clubId}", ['tagline' => 'Nope'])->assertForbidden();
        $this->actingAs($actor)->postJson("/api/v1/clubs/{$clubId}/courts", ['name' => 'Court X'])->assertForbidden();
        $this->actingAs($actor)->postJson("/api/v1/clubs/{$clubId}/payment-methods", ['name' => 'Cash', 'type' => 'cash'])->assertForbidden();
    }
});

test('compat venue shared desk routes allow owner and staff but reject player, organizer, admin, and sysadmin', function (): void {
    $clubId = $this->tenant->id;

    foreach (['owner', 'staff'] as $allowed) {
        $this->actingAs($this->actors[$allowed])->getJson("/api/v1/clubs/{$clubId}")->assertOk();
        $this->actingAs($this->actors[$allowed])->getJson("/api/v1/clubs/{$clubId}/receipts")->assertOk();
    }

    foreach (['player', 'organizer', 'admin', 'sysadmin'] as $denied) {
        $this->actingAs($this->actors[$denied])->getJson("/api/v1/clubs/{$clubId}")->assertForbidden();
        $this->actingAs($this->actors[$denied])->getJson("/api/v1/clubs/{$clubId}/receipts")->assertForbidden();
    }
});

test('staff sub-roles are strictly manager, frontdesk, and scorer under the staff role', function (): void {
    $clubId = $this->tenant->id;

    // Create a staff member with staff_role = manager
    $createResponse = $this->actingAs($this->owner)->postJson("/api/v1/clubs/{$clubId}/staff", [
        'name' => 'Manager Maya',
        'email' => 'maya.staff@courtflex.test',
        'password' => 'Password123!',
        'staff_role' => 'manager',
    ]);

    $createResponse->assertCreated()
        ->assertJsonPath('data.role_key', 'staff')
        ->assertJsonPath('data.staff_role', 'manager');

    $membershipId = $createResponse->json('data.membership_id');
    $managerUser = User::where('email', 'maya.staff@courtflex.test')->firstOrFail();

    // Manager staff stays strictly in the staff role (cannot access organizer or owner endpoints)
    $this->actingAs($managerUser)
        ->withHeader('X-Tenant-ID', (string) $clubId)
        ->getJson('/api/v1/staff/dashboard')
        ->assertOk();

    $this->actingAs($managerUser)
        ->getJson('/api/v1/organizers/dashboard')
        ->assertForbidden();

    $this->actingAs($managerUser)
        ->withHeader('X-Tenant-ID', (string) $clubId)
        ->getJson('/api/v1/owners/dashboard')
        ->assertForbidden();

    // Update staff_role to scorer
    $this->actingAs($this->owner)
        ->patchJson("/api/v1/clubs/{$clubId}/staff/{$membershipId}", ['staff_role' => 'scorer'])
        ->assertOk()
        ->assertJsonPath('data.role_key', 'staff')
        ->assertJsonPath('data.staff_role', 'scorer');

    // Invalid staff_role is rejected
    $this->actingAs($this->owner)
        ->patchJson("/api/v1/clubs/{$clubId}/staff/{$membershipId}", ['staff_role' => 'court_attendant'])
        ->assertUnprocessable();
});

test('database backups are strictly sysadmin-only and removed from admin', function (): void {
    // Removed from /api/v1/admin/*
    $this->actingAs($this->admin)->getJson('/api/v1/admin/database-backups')->assertNotFound();
    $this->actingAs($this->admin)->getJson('/api/v1/admin/backup-schedules')->assertNotFound();

    // Only sysadmin can access /api/v1/sysadmin/database-backups
    $this->actingAs($this->sysadmin)->getJson('/api/v1/sysadmin/database-backups')->assertOk();

    foreach (['player', 'owner', 'staff', 'organizer', 'admin'] as $role) {
        $this->actingAs($this->actors[$role])->getJson('/api/v1/sysadmin/database-backups')->assertForbidden();
    }
});

test('organizer clubs endpoint is strictly organizer-only and player clubs stays player-only', function (): void {
    $club = Club::create([
        'tenant_id' => $this->tenant->id,
        'creator_id' => $this->organizer->id,
        'name' => 'Metro Dinkers',
        'slug' => 'metro-dinkers',
        'privacy' => 'public',
        'status' => 'active',
        'max_members' => 100,
    ]);

    ClubMember::create([
        'club_id' => $club->id,
        'user_id' => $this->organizer->id,
        'role' => 'owner',
        'status' => 'active',
        'joined_at' => now(),
    ]);

    // Organizer reads their managed clubs via /api/v1/organizer/clubs
    $this->actingAs($this->organizer)
        ->getJson('/api/v1/organizer/clubs')
        ->assertOk()
        ->assertJsonPath('data.0.club.name', 'Metro Dinkers')
        ->assertJsonPath('data.0.can_manage', true)
        ->assertJsonPath('data.0.can_host', true);

    // Organizer cannot call /api/v1/player/clubs
    $this->actingAs($this->organizer)
        ->getJson('/api/v1/player/clubs')
        ->assertForbidden();

    // Non-organizers cannot call /api/v1/organizer/clubs
    foreach (['player', 'owner', 'staff', 'admin', 'sysadmin'] as $denied) {
        $this->actingAs($this->actors[$denied])
            ->getJson('/api/v1/organizer/clubs')
            ->assertForbidden();
    }
});

test('staff sub-roles enforce detailed responsibilities across manager, frontdesk, and scorer', function (): void {
    $clubId = $this->tenant->id;
    $date = now()->toDateString();

    // Create manager and scorer staff members (frontdesk is $this->staff)
    $managerRes = $this->actingAs($this->owner)->postJson("/api/v1/clubs/{$clubId}/staff", [
        'name' => 'Manager Role User',
        'email' => 'manager.role@courtflex.test',
        'password' => 'Password123!',
        'staff_role' => 'manager',
    ])->assertCreated();

    $scorerRes = $this->actingAs($this->owner)->postJson("/api/v1/clubs/{$clubId}/staff", [
        'name' => 'Scorer Role User',
        'email' => 'scorer.role@courtflex.test',
        'password' => 'Password123!',
        'staff_role' => 'scorer',
    ])->assertCreated();

    $manager = User::where('email', 'manager.role@courtflex.test')->firstOrFail();
    $scorer = User::where('email', 'scorer.role@courtflex.test')->firstOrFail();

    // MePayload emits exact per-sub-role permissions
    $managerPerms = MePayload::for($manager)['memberships'][0]['permissions'];
    $frontdeskPerms = MePayload::for($this->staff)['memberships'][0]['permissions'];
    $scorerPerms = MePayload::for($scorer)['memberships'][0]['permissions'];

    expect($managerPerms)->toContain('viewClubReports', 'manageCourts', 'manageOpenPlay')
        ->not->toContain('manageClubStaff', 'updateClub', 'manageClubSubscription')
        ->and($frontdeskPerms)->toContain('createWalkInBooking', 'recordOnsitePayment', 'checkInOpenPlay')
        ->not->toContain('viewClubReports', 'manageCourts', 'manageOpenPlay')
        ->and($scorerPerms)->toContain('viewBookings', 'checkInOpenPlay')
        ->not->toContain('createWalkInBooking', 'recordOnsitePayment', 'viewClubReports');

    // Reports: owner & manager allowed; frontdesk & scorer denied
    $this->actingAs($this->owner)->getJson("/api/v1/clubs/{$clubId}/reports/daily?date={$date}")->assertOk();
    $this->actingAs($manager)->getJson("/api/v1/clubs/{$clubId}/reports/daily?date={$date}")->assertOk();
    $this->actingAs($this->staff)->getJson("/api/v1/clubs/{$clubId}/reports/daily?date={$date}")->assertForbidden();
    $this->actingAs($scorer)->getJson("/api/v1/clubs/{$clubId}/reports/daily?date={$date}")->assertForbidden();

    // Owner-only settings & staff management stay blocked for manager
    $this->actingAs($manager)->patchJson("/api/v1/clubs/{$clubId}", ['name' => 'Hijacked'])->assertForbidden();
    $this->actingAs($manager)->getJson("/api/v1/clubs/{$clubId}/staff")->assertForbidden();

    // Walk-in booking desk mutation blocked for scorer
    $this->actingAs($scorer)->postJson("/api/v1/clubs/{$clubId}/bookings/walk-in", [])->assertForbidden();
});

test('sysadmin records answer the same whether or not they exist to anyone else', function (): void {
    $log = ErrorLog::query()->create([
        'fingerprint' => str_repeat('a', 64), 'level' => 'error', 'source' => 'backend', 'message' => 'Test', 'occurred_at' => now(),
    ]);

    foreach (['player', 'owner', 'staff', 'organizer', 'admin'] as $role) {
        foreach (["error-logs/{$log->id}", 'error-logs/999999', 'database-backups/999999', 'database-backups/operations/999999'] as $path) {
            $this->actingAs($this->actors[$role])->getJson("/api/v1/sysadmin/{$path}")->assertForbidden();
        }
    }

    $this->actingAs($this->sysadmin)->getJson('/api/v1/sysadmin/error-logs/999999')->assertNotFound();
    $this->actingAs($this->sysadmin)->getJson("/api/v1/sysadmin/error-logs/{$log->id}")->assertOk();
});
