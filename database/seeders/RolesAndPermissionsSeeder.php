<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;

class RolesAndPermissionsSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $permissions = [
            // Tenants
            ['name' => 'tenants.manage', 'label' => 'Manage All Tenants', 'group' => 'tenants'],
            ['name' => 'tenants.view', 'label' => 'View Tenant Details', 'group' => 'tenants'],
            ['name' => 'tenants.update', 'label' => 'Update Tenant Profile', 'group' => 'tenants'],

            // Staff
            ['name' => 'staff.manage', 'label' => 'Manage Facility Staff', 'group' => 'staff'],
            ['name' => 'staff.view', 'label' => 'View Facility Staff', 'group' => 'staff'],

            // Facilities & Courts
            ['name' => 'facilities.manage', 'label' => 'Manage Facilities', 'group' => 'facilities'],
            ['name' => 'facilities.view', 'label' => 'View Facilities', 'group' => 'facilities'],
            ['name' => 'courts.create', 'label' => 'Create Courts', 'group' => 'courts'],
            ['name' => 'courts.update', 'label' => 'Update Courts', 'group' => 'courts'],
            ['name' => 'courts.delete', 'label' => 'Delete Courts', 'group' => 'courts'],
            ['name' => 'courts.view', 'label' => 'View Courts', 'group' => 'courts'],

            // Bookings
            ['name' => 'bookings.create', 'label' => 'Create Bookings', 'group' => 'bookings'],
            ['name' => 'bookings.view', 'label' => 'View Bookings', 'group' => 'bookings'],
            ['name' => 'bookings.manage', 'label' => 'Manage All Facility Bookings', 'group' => 'bookings'],
            ['name' => 'bookings.cancel', 'label' => 'Cancel Bookings', 'group' => 'bookings'],

            // Payments
            ['name' => 'payments.view', 'label' => 'View Payments', 'group' => 'payments'],
            ['name' => 'payments.verify', 'label' => 'Verify Payments', 'group' => 'payments'],
            ['name' => 'payments.refund', 'label' => 'Issue Refunds', 'group' => 'payments'],

            // Clubs
            ['name' => 'clubs.create', 'label' => 'Create Clubs', 'group' => 'clubs'],
            ['name' => 'clubs.manage', 'label' => 'Manage Clubs', 'group' => 'clubs'],
            ['name' => 'clubs.join', 'label' => 'Join Clubs', 'group' => 'clubs'],
            ['name' => 'clubs.view', 'label' => 'View Clubs', 'group' => 'clubs'],

            // Open Play
            ['name' => 'open_play.create', 'label' => 'Create Open Play Sessions', 'group' => 'open_play'],
            ['name' => 'open_play.manage', 'label' => 'Manage Open Play Sessions', 'group' => 'open_play'],
            ['name' => 'open_play.join', 'label' => 'Join Open Play Sessions', 'group' => 'open_play'],

            // Tournaments
            ['name' => 'tournaments.create', 'label' => 'Create Tournaments', 'group' => 'tournaments'],
            ['name' => 'tournaments.manage', 'label' => 'Manage Tournaments', 'group' => 'tournaments'],
            ['name' => 'tournaments.participate', 'label' => 'Participate in Tournaments', 'group' => 'tournaments'],

            // Scores & Matches
            ['name' => 'scores.submit', 'label' => 'Submit Match Scores', 'group' => 'matches'],
            ['name' => 'scores.verify', 'label' => 'Verify Match Scores', 'group' => 'matches'],

            // Administration & Audit
            ['name' => 'audit_logs.view', 'label' => 'View Audit Logs', 'group' => 'admin'],
            ['name' => 'settings.manage', 'label' => 'Manage Platform Settings', 'group' => 'admin'],

            // Database Backups
            ['name' => 'database_backups.view', 'label' => 'View Database Backups', 'group' => 'database_backups'],
            ['name' => 'database_backups.create', 'label' => 'Create Database Backups', 'group' => 'database_backups'],
            ['name' => 'database_backups.delete', 'label' => 'Delete Database Backups', 'group' => 'database_backups'],
            ['name' => 'database_backups.restore', 'label' => 'Restore Database Backups', 'group' => 'database_backups'],
            ['name' => 'database_backups.manage_schedule', 'label' => 'Manage Database Backup Schedules', 'group' => 'database_backups'],

            // Facility payment methods & court front
            ['name' => 'payment_methods.manage', 'label' => 'Manage Facility Payment Methods', 'group' => 'payment_methods'],
            ['name' => 'court_front.manage', 'label' => 'Manage Court Front', 'group' => 'court_front'],

            // System Operations Administrator (sysadmin)
            ['name' => 'system_health.view', 'label' => 'View System Health & Metrics', 'group' => 'sysadmin'],
            ['name' => 'system_logs.view', 'label' => 'View System, Email & Audit Logs', 'group' => 'sysadmin'],
            ['name' => 'system_config.view', 'label' => 'View Masked Runtime & Environment Configuration', 'group' => 'sysadmin'],
            ['name' => 'system_config.manage', 'label' => 'Manage Safe Runtime System Configuration', 'group' => 'sysadmin'],
            ['name' => 'system_ops.manage', 'label' => 'Run System Operations Actions', 'group' => 'sysadmin'],
        ];

        $permissionModels = [];
        foreach ($permissions as $p) {
            $permissionModels[$p['name']] = Permission::firstOrCreate(
                ['name' => $p['name']],
                ['label' => $p['label'], 'group' => $p['group']]
            );
        }

        // Roles
        $sysadminExclusivePermissions = [
            'system_health.view',
            'system_logs.view',
            'system_config.view',
            'system_config.manage',
            'system_ops.manage',
            'database_backups.view',
            'database_backups.create',
            'database_backups.delete',
            'database_backups.restore',
            'database_backups.manage_schedule',
        ];

        $admin = Role::firstOrCreate(
            ['name' => 'admin'],
            ['label' => 'Admin', 'scope' => 'platform', 'description' => 'Platform business administrator managing venues, users, billing, and moderation.']
        );
        $admin->update(['label' => 'Admin']);
        $admin->permissions()->sync(
            collect($permissionModels)
                ->except($sysadminExclusivePermissions)
                ->pluck('id')
        );

        $sysadmin = Role::firstOrCreate(
            ['name' => 'sysadmin'],
            ['label' => 'System Admin', 'scope' => 'platform', 'description' => 'System administrator for infrastructure health, backups, logs, and runtime configuration.']
        );
        $sysadmin->update(['label' => 'System Admin']);
        $sysadminPermissions = [
            ...$sysadminExclusivePermissions,
            'audit_logs.view',
        ];
        $sysadmin->permissions()->sync(
            collect($sysadminPermissions)->map(fn (string $slug) => $permissionModels[$slug]->id ?? null)->filter()
        );

        $owner = Role::firstOrCreate(
            ['name' => 'owner'],
            ['label' => 'Owner', 'scope' => 'tenant', 'description' => 'Facility owner managing courts, staff, pricing, and venue operations.']
        );
        $owner->update(['label' => 'Owner']);
        $ownerPermissions = [
            'tenants.view', 'tenants.update', 'staff.manage', 'staff.view',
            'facilities.manage', 'facilities.view', 'courts.create', 'courts.update', 'courts.delete', 'courts.view',
            'bookings.create', 'bookings.view', 'bookings.manage', 'bookings.cancel',
            'payments.view', 'payments.verify', 'payments.refund',
            'open_play.create', 'open_play.manage',
            'tournaments.create', 'tournaments.manage',
            'scores.submit', 'scores.verify',
            'audit_logs.view',
            'payment_methods.manage', 'court_front.manage',
        ];
        $owner->permissions()->sync(
            collect($ownerPermissions)->map(fn ($slug) => $permissionModels[$slug]->id ?? null)->filter()
        );

        $staff = Role::firstOrCreate(
            ['name' => 'staff'],
            ['label' => 'Staff', 'scope' => 'tenant', 'description' => 'Venue staff (manager, frontdesk, scorer) handling day-to-day bookings, check-ins, and scoring.']
        );
        $staff->update(['label' => 'Staff']);
        $staffPermissions = [
            'courts.view', 'bookings.view', 'bookings.manage',
            'payments.view', 'payments.verify',
            'open_play.manage', 'scores.submit', 'scores.verify',
        ];
        $staff->permissions()->sync(
            collect($staffPermissions)->map(fn ($slug) => $permissionModels[$slug]->id ?? null)->filter()
        );

        $player = Role::firstOrCreate(
            ['name' => 'player'],
            ['label' => 'Player', 'scope' => 'platform', 'description' => 'Global player who can book courts, join clubs, and participate in events.']
        );
        $player->update(['label' => 'Player']);
        $playerPermissions = [
            'facilities.view', 'courts.view',
            'bookings.create', 'bookings.view', 'bookings.cancel',
            'clubs.view', 'clubs.join',
            'open_play.join', 'tournaments.participate',
        ];
        $player->permissions()->sync(
            collect($playerPermissions)->map(fn ($slug) => $permissionModels[$slug]->id ?? null)->filter()
        );

        $organizer = Role::firstOrCreate(
            ['name' => 'organizer'],
            ['label' => 'Organizer', 'scope' => 'tenant', 'description' => 'Community and event organizer managing clubs, open play, and tournaments.']
        );
        $organizer->update(['label' => 'Organizer']);
        $organizerPermissions = [
            'clubs.create', 'clubs.manage', 'clubs.view',
            'open_play.create', 'open_play.manage',
            'tournaments.create', 'tournaments.manage',
            'scores.submit', 'scores.verify',
        ];
        $organizer->permissions()->sync(
            collect($organizerPermissions)->map(fn ($slug) => $permissionModels[$slug]->id ?? null)->filter()
        );
    }
}
