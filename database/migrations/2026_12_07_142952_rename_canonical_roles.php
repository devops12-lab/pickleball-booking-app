<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Permissions that belong exclusively to `sysadmin` and must not remain on `admin`.
     *
     * @var list<string>
     */
    private const SYSADMIN_EXCLUSIVE_PERMISSIONS = [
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

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::hasTable('roles')) {
            return;
        }

        DB::transaction(function (): void {
            $this->renameRole('club_manager', 'organizer', 'Organizer');
            $this->renameRole('system_admin', 'admin', 'Admin');

            foreach ([
                'sysadmin' => 'System Admin',
                'owner' => 'Owner',
                'staff' => 'Staff',
                'player' => 'Player',
            ] as $name => $label) {
                DB::table('roles')
                    ->where('name', $name)
                    ->update(['label' => $label, 'updated_at' => now()]);
            }

            // Ensure `admin` does not retain `sysadmin`-exclusive permissions in production
            // even before RolesAndPermissionsSeeder is re-run.
            if (Schema::hasTable('permissions') && Schema::hasTable('role_permissions')) {
                $adminRoleId = DB::table('roles')->where('name', 'admin')->value('id');
                if ($adminRoleId !== null) {
                    $sysadminPermissionIds = DB::table('permissions')
                        ->whereIn('name', self::SYSADMIN_EXCLUSIVE_PERMISSIONS)
                        ->pluck('id')
                        ->all();

                    if ($sysadminPermissionIds !== []) {
                        DB::table('role_permissions')
                            ->where('role_id', $adminRoleId)
                            ->whereIn('permission_id', $sysadminPermissionIds)
                            ->delete();
                    }
                }
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (! Schema::hasTable('roles')) {
            return;
        }

        DB::transaction(function (): void {
            $this->renameRole('organizer', 'club_manager', 'Club Manager / Organizer');
            $this->renameRole('admin', 'system_admin', 'System Administrator');

            DB::table('roles')
                ->where('name', 'sysadmin')
                ->update(['label' => 'System Operations Administrator', 'updated_at' => now()]);
        });
    }

    private function renameRole(string $from, string $to, string $label): void
    {
        $source = DB::table('roles')->where('name', $from)->first();

        if ($source === null) {
            return;
        }

        $target = DB::table('roles')->where('name', $to)->first();

        if ($target !== null) {
            if (Schema::hasTable('tenant_users')) {
                DB::table('tenant_users')
                    ->where('role_id', $source->id)
                    ->update(['role_id' => $target->id, 'updated_at' => now()]);
            }

            if (Schema::hasTable('staff_invitations')) {
                DB::table('staff_invitations')
                    ->where('role_id', $source->id)
                    ->update(['role_id' => $target->id, 'updated_at' => now()]);
            }

            if (Schema::hasTable('role_permissions')) {
                $existingTargetPermissionIds = DB::table('role_permissions')
                    ->where('role_id', $target->id)
                    ->pluck('permission_id')
                    ->all();

                $sourcePermissionIds = DB::table('role_permissions')
                    ->where('role_id', $source->id)
                    ->pluck('permission_id')
                    ->all();

                foreach (array_diff($sourcePermissionIds, $existingTargetPermissionIds) as $permissionId) {
                    DB::table('role_permissions')->insert([
                        'role_id' => $target->id,
                        'permission_id' => $permissionId,
                    ]);
                }

                DB::table('role_permissions')
                    ->where('role_id', $source->id)
                    ->delete();
            }

            DB::table('roles')
                ->where('id', $source->id)
                ->delete();

            DB::table('roles')
                ->where('id', $target->id)
                ->update(['label' => $label, 'updated_at' => now()]);

            return;
        }

        DB::table('roles')
            ->where('id', $source->id)
            ->update([
                'name' => $to,
                'label' => $label,
                'updated_at' => now(),
            ]);
    }
};
