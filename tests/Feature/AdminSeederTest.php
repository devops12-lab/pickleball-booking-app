<?php

use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use Database\Seeders\AdminSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

it('seeds two platform admin accounts with system_admin role and not sysadmin', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->seed(AdminSeeder::class);

    $admin1 = User::query()->where('email', 'admin1@courtflex.online')->first();
    $admin2 = User::query()->where('email', 'admin2@courtflex.online')->first();

    expect($admin1)->not->toBeNull();
    expect($admin2)->not->toBeNull();

    foreach ([$admin1, $admin2] as $admin) {
        expect($admin->account_status)->toBe('active');
        expect($admin->email_verified_at)->not->toBeNull();
        expect(Hash::check('Password123!', $admin->password))->toBeTrue();
        expect($admin->isSystemAdmin())->toBeTrue();
        expect($admin->isSysadmin())->toBeFalse();
    }

    $platformTenant = Tenant::query()->where('slug', 'platform-admin')->first();
    expect($platformTenant)->not->toBeNull();
    expect(TenantUser::query()->where('tenant_id', $platformTenant->id)->count())->toBe(2);
});

it('is idempotent when run multiple times and respects configured credentials', function (): void {
    config()->set('auth.seeded_admins', [
        [
            'name' => 'Primary Admin',
            'email' => 'primary.admin@courtflex.online',
            'password' => 'SecretPass1!',
        ],
        [
            'name' => 'Secondary Admin',
            'email' => 'secondary.admin@courtflex.online',
            'password' => 'SecretPass2!',
        ],
    ]);

    $this->seed(RolesAndPermissionsSeeder::class);
    $this->seed(AdminSeeder::class);
    $this->seed(AdminSeeder::class);

    expect(User::query()->whereIn('email', [
        'primary.admin@courtflex.online',
        'secondary.admin@courtflex.online',
    ])->count())->toBe(2);

    $primary = User::query()->where('email', 'primary.admin@courtflex.online')->firstOrFail();
    expect($primary->name)->toBe('Primary Admin');
    expect(Hash::check('SecretPass1!', $primary->password))->toBeTrue();
    expect($primary->isSystemAdmin())->toBeTrue();
});
