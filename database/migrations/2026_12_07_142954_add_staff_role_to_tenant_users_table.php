<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::hasTable('tenant_users')) {
            return;
        }

        if (! Schema::hasColumn('tenant_users', 'staff_role')) {
            Schema::table('tenant_users', function (Blueprint $table): void {
                $table->string('staff_role', 32)->nullable()->after('role_id');
            });
        }

        if (Schema::hasTable('roles')) {
            $staffRoleId = DB::table('roles')->where('name', 'staff')->value('id');

            if ($staffRoleId !== null) {
                DB::table('tenant_users')
                    ->where('role_id', $staffRoleId)
                    ->whereNull('staff_role')
                    ->update(['staff_role' => 'frontdesk', 'updated_at' => now()]);
            }
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('tenant_users') && Schema::hasColumn('tenant_users', 'staff_role')) {
            Schema::table('tenant_users', function (Blueprint $table): void {
                $table->dropColumn('staff_role');
            });
        }
    }
};
