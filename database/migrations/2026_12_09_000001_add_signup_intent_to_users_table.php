<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Marks an account that registered with an intent that needs a follow-up step
     * before its real role exists (for example a Google venue-owner signup that has
     * not submitted its venue yet). Nullable and additive, so existing rows are
     * unaffected and no backfill is required.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'signup_intent')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->string('signup_intent', 32)
                    ->nullable()
                    ->after('auth_provider')
                    ->index();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasColumn('users', 'signup_intent')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->dropIndex(['signup_intent']);
                $table->dropColumn('signup_intent');
            });
        }
    }
};
