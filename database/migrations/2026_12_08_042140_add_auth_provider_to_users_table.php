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
        if (! Schema::hasColumn('users', 'auth_provider')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->string('auth_provider', 32)
                    ->default('password')
                    ->after('password')
                    ->index();
            });
        }

        // Backfill existing Google-registered users safely without touching password accounts.
        if (Schema::hasTable('user_auth_providers')) {
            $googleUserIds = DB::table('user_auth_providers')
                ->where('provider', 'google')
                ->pluck('user_id')
                ->all();

            if ($googleUserIds !== []) {
                DB::table('users')
                    ->whereIn('id', $googleUserIds)
                    ->update(['auth_provider' => 'google']);
            }
        }

        if (Schema::hasColumn('users', 'google_id')) {
            DB::table('users')
                ->whereNotNull('google_id')
                ->where('google_id', '!=', '')
                ->update(['auth_provider' => 'google']);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasColumn('users', 'auth_provider')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->dropIndex(['auth_provider']);
                $table->dropColumn('auth_provider');
            });
        }
    }
};
