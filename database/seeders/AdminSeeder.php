<?php

namespace Database\Seeders;

use App\Models\PlayerStatistic;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class AdminSeeder extends Seeder
{
    /**
     * Seed the platform Admin (`admin`) accounts.
     *
     * Runs in all environments (including production) and is safe to re-run:
     * existing accounts keep their passwords while always ensuring active
     * membership with the canonical `admin` role.
     */
    public function run(): void
    {
        if (Role::query()->count() === 0) {
            $this->call(RolesAndPermissionsSeeder::class);
        }

        $adminRole = Role::firstOrCreate(
            ['name' => 'admin'],
            [
                'label' => 'Admin',
                'scope' => 'platform',
                'description' => 'Platform business administrator managing venues, users, billing, and moderation.',
            ]
        );

        $systemTenant = Tenant::firstOrCreate(
            ['slug' => 'platform-admin'],
            [
                'name' => 'CourtFlex Platform System',
                'business_email' => (string) config('mail.from.address', 'support@courtflex.online'),
                'status' => 'active',
            ]
        );

        /** @var array<int, array{name: string, email: string, password: string}> $admins */
        $admins = config('auth.seeded_admins', [
            [
                'name' => 'CourtFlex Admin',
                'email' => 'courtflex@admin.dev',
                'password' => 'CourtFlex@2026',
            ],
            [
                'name' => 'Clark Ong Admin',
                'email' => 'clarkong@courtflex.online',
                'password' => 'CourtFlex@2026',
            ],
        ]);

        foreach ($admins as $account) {
            $email = strtolower(trim((string) ($account['email'] ?? '')));

            if ($email === '') {
                continue;
            }

            $user = User::firstOrCreate(
                ['email' => $email],
                [
                    'name' => (string) ($account['name'] ?? 'CourtFlex Admin'),
                    'password' => Hash::make((string) ($account['password'] ?? 'Password123!')),
                    'account_status' => 'active',
                    'email_verified_at' => now(),
                ]
            );

            PlayerStatistic::firstOrCreate(
                ['user_id' => $user->id],
                ['current_rating' => 1500.00]
            );

            TenantUser::updateOrCreate(
                [
                    'tenant_id' => $systemTenant->id,
                    'user_id' => $user->id,
                ],
                [
                    'role_id' => $adminRole->id,
                    'staff_role' => null,
                    'status' => 'active',
                ]
            );
        }
    }
}
