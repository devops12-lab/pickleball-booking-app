<?php

namespace Database\Seeders;

use App\Models\Club;
use App\Models\ClubMember;
use App\Models\Court;
use App\Models\Facility;
use App\Models\PlayerProfile;
use App\Models\PlayerStatistic;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use App\Models\VenueProfile;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DemoUsersSeeder extends Seeder
{
    public const DEMO_PASSWORD = 'Password123!';

    /**
     * Seed idempotent demo accounts for player, owner, staff (manager,
     * frontdesk, scorer), and organizer along with a sample venue & club.
     */
    public function run(): void
    {
        if (Role::query()->count() === 0) {
            $this->call(RolesAndPermissionsSeeder::class);
        }

        $ownerRole = Role::where('name', 'owner')->firstOrFail();
        $staffRole = Role::where('name', 'staff')->firstOrFail();
        $organizerRole = Role::where('name', 'organizer')->firstOrFail();

        // 1. Demo Venue Tenant + Facility + Courts
        $tenant = Tenant::firstOrCreate(
            ['slug' => 'courtflex-demo-arena'],
            [
                'name' => 'CourtFlex Demo Arena',
                'business_email' => 'arena@demo.courtflex.test',
                'business_phone' => '+63 917 000 0001',
                'address' => '100 Pickleball Drive, BGC, Taguig',
                'status' => 'active',
            ]
        );

        VenueProfile::firstOrCreate(
            ['tenant_id' => $tenant->id],
            [
                'status' => 'active',
                'tagline' => 'Premier indoor & outdoor pickleball courts.',
                'description' => 'Demo facility seeded for local testing and walkthroughs.',
                'contact_email' => 'arena@demo.courtflex.test',
                'contact_phone' => '+63 917 000 0001',
                'address' => '100 Pickleball Drive, BGC',
                'city' => 'Taguig',
                'province' => 'Metro Manila',
                'timezone' => 'Asia/Manila',
            ]
        );

        $facility = Facility::firstOrCreate(
            ['tenant_id' => $tenant->id, 'slug' => 'demo-main-hall'],
            [
                'name' => 'Demo Main Hall',
                'address' => '100 Pickleball Drive, BGC',
                'city' => 'Taguig',
                'is_active' => true,
            ]
        );

        Court::firstOrCreate(
            ['tenant_id' => $tenant->id, 'facility_id' => $facility->id, 'name' => 'Demo Court 1'],
            [
                'court_code' => 'DC-01',
                'court_type' => 'indoor',
                'surface_type' => 'acrylic',
                'hourly_rate' => 500.00,
                'status' => 'active',
                'is_active' => true,
            ]
        );

        Court::firstOrCreate(
            ['tenant_id' => $tenant->id, 'facility_id' => $facility->id, 'name' => 'Demo Court 2'],
            [
                'court_code' => 'DC-02',
                'court_type' => 'outdoor',
                'surface_type' => 'concrete',
                'hourly_rate' => 400.00,
                'status' => 'active',
                'is_active' => true,
            ]
        );

        // 2. Demo Player (`player`)
        $player = User::firstOrCreate(
            ['email' => 'player@demo.courtflex.test'],
            [
                'name' => 'Demo Player',
                'phone' => '+63 917 000 0100',
                'password' => Hash::make(self::DEMO_PASSWORD),
                'account_status' => 'active',
                'email_verified_at' => now(),
            ]
        );

        PlayerProfile::firstOrCreate(
            ['user_id' => $player->id],
            [
                'display_name' => 'Demo Player',
                'skill_level' => 'intermediate',
                'play_formats' => ['singles', 'doubles'],
                'preferred_times' => ['morning', 'evening'],
                'visibility' => 'public',
                'onboarded_at' => now(),
            ]
        );

        PlayerStatistic::firstOrCreate(
            ['user_id' => $player->id],
            ['current_rating' => 1250.00]
        );

        // 3. Demo Owner (`owner`)
        $owner = User::firstOrCreate(
            ['email' => 'owner@demo.courtflex.test'],
            [
                'name' => 'Demo Owner',
                'phone' => '+63 917 000 0200',
                'password' => Hash::make(self::DEMO_PASSWORD),
                'account_status' => 'active',
                'email_verified_at' => now(),
            ]
        );

        TenantUser::updateOrCreate(
            ['tenant_id' => $tenant->id, 'user_id' => $owner->id],
            ['role_id' => $ownerRole->id, 'staff_role' => null, 'status' => 'active']
        );

        // 4. Demo Staff (`staff` with sub-roles: manager, frontdesk, scorer)
        $staffAccounts = [
            'manager' => ['name' => 'Demo Staff Manager', 'email' => 'staff.manager@demo.courtflex.test', 'phone' => '+63 917 000 0301'],
            'frontdesk' => ['name' => 'Demo Staff Frontdesk', 'email' => 'staff.frontdesk@demo.courtflex.test', 'phone' => '+63 917 000 0302'],
            'scorer' => ['name' => 'Demo Staff Scorer', 'email' => 'staff.scorer@demo.courtflex.test', 'phone' => '+63 917 000 0303'],
        ];

        foreach ($staffAccounts as $subRole => $details) {
            $staffUser = User::firstOrCreate(
                ['email' => $details['email']],
                [
                    'name' => $details['name'],
                    'phone' => $details['phone'],
                    'password' => Hash::make(self::DEMO_PASSWORD),
                    'account_status' => 'active',
                    'email_verified_at' => now(),
                ]
            );

            TenantUser::updateOrCreate(
                ['tenant_id' => $tenant->id, 'user_id' => $staffUser->id],
                [
                    'role_id' => $staffRole->id,
                    'staff_role' => $subRole,
                    'status' => 'active',
                ]
            );
        }

        // 5. Demo Organizer (`organizer`) + Demo Community Club
        $organizer = User::firstOrCreate(
            ['email' => 'organizer@demo.courtflex.test'],
            [
                'name' => 'Demo Organizer',
                'phone' => '+63 917 000 0400',
                'password' => Hash::make(self::DEMO_PASSWORD),
                'account_status' => 'active',
                'email_verified_at' => now(),
                'organizer_status' => 'approved',
                'organizer_approved_at' => now(),
            ]
        );

        TenantUser::updateOrCreate(
            ['tenant_id' => $tenant->id, 'user_id' => $organizer->id],
            ['role_id' => $organizerRole->id, 'staff_role' => null, 'status' => 'active']
        );

        $club = Club::firstOrCreate(
            ['slug' => 'demo-pickleball-community'],
            [
                'tenant_id' => $tenant->id,
                'home_venue_id' => $tenant->id,
                'creator_id' => $organizer->id,
                'name' => 'Demo Pickleball Community',
                'description' => 'Demo community club hosted by Demo Organizer.',
                'privacy' => 'public',
                'status' => 'active',
                'max_members' => 100,
            ]
        );

        ClubMember::updateOrCreate(
            ['club_id' => $club->id, 'user_id' => $organizer->id],
            ['role' => 'owner', 'status' => 'active']
        );
    }
}
