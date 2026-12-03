<?php

namespace Database\Seeders;

use App\Enums\PlatformPaymentMethodType;
use App\Models\PlatformPaymentMethod;
use App\Models\PlayerStatistic;
use App\Models\Role;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class PlatformAdminSeeder extends Seeder
{
    /**
     * Seed the demo Super Admin, the system tenant and subscription plans.
     *
     * Production admin accounts are created via `php artisan admin:create`.
     */
    public function run(): void
    {
        $adminRole = Role::where('name', 'system_admin')->first();

        $admin = User::firstOrCreate(
            ['email' => 'admin@courtflex.test'],
            [
                'name' => 'CourtFlex Administrator',
                'password' => Hash::make('Password123!'),
                'account_status' => 'active',
                'email_verified_at' => now(),
            ]
        );

        PlayerStatistic::firstOrCreate(
            ['user_id' => $admin->id],
            ['current_rating' => 1500.00]
        );

        // System tenant for platform-wide operations
        $systemTenant = Tenant::firstOrCreate(
            ['slug' => 'platform-admin'],
            [
                'name' => 'CourtFlex Platform System',
                'business_email' => 'admin@courtflex.test',
                'status' => 'active',
            ]
        );

        if ($adminRole !== null) {
            TenantUser::firstOrCreate(
                [
                    'tenant_id' => $systemTenant->id,
                    'user_id' => $admin->id,
                ],
                [
                    'role_id' => $adminRole->id,
                    'status' => 'active',
                ]
            );
        }

        // Seed subscription plans
        SubscriptionPlan::firstOrCreate(
            ['slug' => 'free'],
            [
                'name' => 'Free',
                'description' => 'Get started with basic court management at no cost.',
                'price' => 0.00,
                'billing_interval' => 'monthly',
                'max_courts' => 2,
                'max_staff' => 1,
                'features' => ['court_booking', 'basic_reporting'],
                'is_active' => true,
                'sort_order' => 1,
            ]
        );

        SubscriptionPlan::firstOrCreate(
            ['slug' => 'starter'],
            [
                'name' => 'Starter',
                'description' => 'For boutique pickleball venues with up to 4 courts.',
                'price' => 1499.00,
                'billing_interval' => 'monthly',
                'max_courts' => 4,
                'max_staff' => 3,
                'features' => ['court_booking', 'payment_verification', 'basic_reporting'],
                'is_active' => true,
                'sort_order' => 2,
            ]
        );

        SubscriptionPlan::firstOrCreate(
            ['slug' => 'professional'],
            [
                'name' => 'Professional',
                'description' => 'For growing venues with tournaments, open play, and advanced analytics.',
                'price' => 2999.00,
                'billing_interval' => 'monthly',
                'max_courts' => 10,
                'max_staff' => 8,
                'features' => ['court_booking', 'payment_verification', 'tournaments', 'open_play', 'analytics', 'basic_reporting'],
                'is_active' => true,
                'sort_order' => 3,
            ]
        );

        // Where owners send their plan payment. GCash and Maya start as off
        // placeholders: the Super Admin adds the account details and turns them
        // on under Payment channels. Only seeded when the table is empty, so a
        // reseed never resurrects a channel the admin deleted on purpose.
        if (PlatformPaymentMethod::query()->count() === 0) {
            PlatformPaymentMethod::create([
                'name' => 'GCash',
                'type' => PlatformPaymentMethodType::Gcash,
                'account_name' => 'CourtFlex',
                'account_number' => null,
                'is_active' => false,
                'sort_order' => 1,
            ]);

            PlatformPaymentMethod::create([
                'name' => 'Maya',
                'type' => PlatformPaymentMethodType::Maya,
                'account_name' => 'CourtFlex',
                'account_number' => null,
                'is_active' => false,
                'sort_order' => 2,
            ]);
        }

        SubscriptionPlan::firstOrCreate(
            ['slug' => 'business'],
            [
                'name' => 'Business',
                'description' => 'For high-capacity venues with unlimited courts, club management, and full platform access.',
                'price' => 4999.00,
                'billing_interval' => 'monthly',
                'max_courts' => 50,
                'max_staff' => 25,
                'features' => ['court_booking', 'payment_verification', 'tournaments', 'open_play', 'club_management', 'analytics', 'basic_reporting', 'priority_support'],
                'is_active' => true,
                'sort_order' => 4,
            ]
        );
    }
}
