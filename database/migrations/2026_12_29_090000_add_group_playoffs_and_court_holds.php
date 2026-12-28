<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Skill groups with their own playoffs and scoring limits, and courts a host can
 * pause or close. Every column is optional, so running sessions stay as they are.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('open_play_groups', function (Blueprint $table): void {
            $table->unsignedSmallInteger('score_cap')->nullable();
            $table->unsignedSmallInteger('time_limit_minutes')->nullable();
            $table->json('playoff_config')->nullable();
            $table->string('competition_stage', 24)->default('qualifying');
        });

        // Plain columns: adding a foreign key makes SQLite rebuild these tables.
        // Null is the whole session.
        Schema::table('open_play_qualification_snapshots', function (Blueprint $table): void {
            $table->unsignedBigInteger('open_play_group_id')->nullable()->index();
        });

        Schema::table('open_play_teams', function (Blueprint $table): void {
            $table->unsignedBigInteger('open_play_group_id')->nullable()->index();
        });

        Schema::table('open_play_court_allocations', function (Blueprint $table): void {
            $table->string('hold_status', 24)->nullable(); // Where the court goes when its match ends.
            $table->string('hold_reason', 160)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('open_play_court_allocations', function (Blueprint $table): void {
            $table->dropColumn(['hold_status', 'hold_reason']);
        });

        foreach (['open_play_teams', 'open_play_qualification_snapshots'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->dropIndex(['open_play_group_id']);
                $table->dropColumn('open_play_group_id');
            });
        }

        Schema::table('open_play_groups', function (Blueprint $table): void {
            $table->dropColumn(['score_cap', 'time_limit_minutes', 'playoff_config', 'competition_stage']);
        });
    }
};
