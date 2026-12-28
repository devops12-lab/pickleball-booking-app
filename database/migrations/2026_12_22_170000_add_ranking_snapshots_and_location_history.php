<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Leaderboard snapshots: one row per player per category/scope/area/day.
        // The rank they held that day is what powers "places gained or lost".
        Schema::table('player_rankings', function (Blueprint $table): void {
            $table->string('scope', 16)->nullable()->after('category');
            $table->string('area_id', 64)->default('')->after('scope');
            $table->unique(['user_id', 'category', 'scope', 'area_id', 'recorded_date'], 'player_rankings_scope_day_unique');
        });

        // Every home-barangay change a player makes, so the cooldown policy can
        // be enforced and location manipulation is auditable. geo_locations ids
        // are strings (PSGC codes), not integers.
        Schema::create('player_location_histories', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('from_barangay_id', 32)->nullable();
            $table->string('to_barangay_id', 32);
            $table->timestamps();

            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::table('player_rankings', function (Blueprint $table): void {
            $table->dropUnique('player_rankings_scope_day_unique');
            $table->dropColumn(['scope', 'area_id']);
        });

        Schema::dropIfExists('player_location_histories');
    }
};
