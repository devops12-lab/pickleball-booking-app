<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Skill groups inside an open play session, each with its own courts and queue.
 * A session without groups keeps running as one queue on all of its courts.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('open_play_groups', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('open_play_session_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->json('levels')->nullable(); // Null: every level.
            $table->decimal('min_rating', 7, 2)->nullable(); // CourtFlex rating, never DUPR.
            $table->decimal('max_rating', 7, 2)->nullable();
            $table->unsignedSmallInteger('max_players')->nullable();
            // Null in any of these follows the session.
            $table->string('match_format', 40)->nullable();
            $table->unsignedSmallInteger('games_per_player')->nullable();
            $table->unsignedSmallInteger('target_score')->nullable();
            $table->unsignedTinyInteger('win_by')->nullable();
            $table->boolean('auto_match')->default(true);
            $table->string('rules', 500)->nullable();
            $table->timestamps();
        });

        // Plain columns: adding a foreign key makes SQLite rebuild these tables.
        // SkillGroups clears them when a group is removed.
        Schema::table('open_play_session_courts', function (Blueprint $table): void {
            $table->unsignedBigInteger('open_play_group_id')->nullable()->index();
        });

        Schema::table('open_play_matches', function (Blueprint $table): void {
            $table->unsignedBigInteger('open_play_group_id')->nullable()->index();
        });

        Schema::table('open_play_participants', function (Blueprint $table): void {
            $table->unsignedBigInteger('open_play_group_id')->nullable()->index();
            $table->string('group_source', 8)->nullable(); // auto | host
            $table->unsignedBigInteger('preferred_group_id')->nullable();
            $table->string('event_level', 20)->nullable(); // The host's level for this session only.
        });
    }

    public function down(): void
    {
        foreach (['open_play_session_courts', 'open_play_matches', 'open_play_participants'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->dropIndex(['open_play_group_id']);
                $table->dropColumn('open_play_group_id');
            });
        }

        Schema::table('open_play_participants', function (Blueprint $table): void {
            $table->dropColumn(['group_source', 'preferred_group_id', 'event_level']);
        });

        Schema::dropIfExists('open_play_groups');
    }
};
