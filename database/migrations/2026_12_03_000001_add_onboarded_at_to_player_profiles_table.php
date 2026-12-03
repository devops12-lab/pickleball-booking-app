<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A profile row no longer means "set up": registration creates one before the
 * player has chosen anything. Onboarding is finished when they save a home
 * barangay, which the last onboarding step does.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('player_profiles', function (Blueprint $table): void {
            $table->timestamp('onboarded_at')->nullable();
        });

        // Existing profiles that picked a home barangay, or were edited at all,
        // went through onboarding. Rows still at their creation time never did.
        DB::table('player_profiles')
            ->whereNull('onboarded_at')
            ->where(function ($query): void {
                $query->whereNotNull('barangay_id')
                    ->orWhereColumn('updated_at', '>', 'created_at');
            })
            ->update(['onboarded_at' => DB::raw('updated_at')]);
    }

    public function down(): void
    {
        Schema::table('player_profiles', function (Blueprint $table): void {
            $table->dropColumn('onboarded_at');
        });
    }
};
