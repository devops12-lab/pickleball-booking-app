<?php

use App\Models\TenantUser;
use App\Models\User;
use Database\Seeders\AdminSeeder;
use Database\Seeders\DemoUsersSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('DemoUsersSeeder is idempotent and seeds strict role-isolated demo accounts', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->seed(DemoUsersSeeder::class);
    // Run a second time to verify idempotency
    $this->seed(DemoUsersSeeder::class);

    $credentials = [
        ['player', 'player@demo.courtflex.test', '/api/v1/players/auth/login'],
        ['owner', 'owner@demo.courtflex.test', '/api/v1/owners/auth/login'],
        ['staff', 'staff.manager@demo.courtflex.test', '/api/v1/staff/auth/login'],
        ['staff', 'staff.frontdesk@demo.courtflex.test', '/api/v1/staff/auth/login'],
        ['staff', 'staff.scorer@demo.courtflex.test', '/api/v1/staff/auth/login'],
        ['organizer', 'organizer@demo.courtflex.test', '/api/v1/organizers/auth/login'],
    ];

    foreach ($credentials as [$expectedRole, $email, $loginUrl]) {
        $this->postJson($loginUrl, [
            'email' => $email,
            'password' => DemoUsersSeeder::DEMO_PASSWORD,
        ])->assertOk()
            ->assertJsonPath('data.user.active_role', $expectedRole);
    }

    // Verify all 3 staff sub-roles are persisted accurately
    foreach (['manager', 'frontdesk', 'scorer'] as $subRole) {
        $staffUser = User::where('email', "staff.{$subRole}@demo.courtflex.test")->firstOrFail();
        $membership = TenantUser::where('user_id', $staffUser->id)->firstOrFail();

        expect($membership->staff_role)->toBe($subRole);
    }
});

test('AdminSeeder ensures every seeded admin user has the canonical admin role', function (): void {
    $this->seed(AdminSeeder::class);

    foreach (config('auth.seeded_admins') as $account) {
        $email = strtolower(trim((string) $account['email']));
        $admin = User::where('email', $email)->firstOrFail();

        expect($admin->hasRole('admin'))->toBeTrue()
            ->and($admin->getAvailableRoles())->toBe(['admin']);

        $this->postJson('/api/v1/admin/auth/login', [
            'email' => $email,
            'password' => (string) $account['password'],
        ])->assertOk()
            ->assertJsonPath('data.user.active_role', 'admin');
    }
});
