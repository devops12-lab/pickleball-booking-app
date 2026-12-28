<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A round-robin schedule for a session, or for one of its skill groups.
 * A planned match gets its official match record when it goes to a court.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('open_play_schedules', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('open_play_session_id')->constrained()->cascadeOnDelete();
            // Null: the session has one line. Plain column, like the group columns on matches.
            $table->unsignedBigInteger('open_play_group_id')->nullable()->index();
            $table->string('format', 10); // rotating | fixed | singles
            $table->unsignedInteger('seed');
            $table->json('settings');
            $table->unsignedSmallInteger('version')->default(1);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('ended_at')->nullable(); // Set when the session stops following it.
            $table->timestamps();
        });

        Schema::create('open_play_schedule_matches', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('open_play_schedule_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('round_number');
            $table->unsignedSmallInteger('position');
            $table->unsignedBigInteger('court_id')->nullable(); // Planned; any free court of the line will do.
            $table->json('team_a');
            $table->json('team_b');
            $table->foreignId('open_play_match_id')->nullable()->unique()->constrained('open_play_matches')->nullOnDelete();
            $table->timestamp('skipped_at')->nullable();
            $table->timestamps();

            $table->unique(['open_play_schedule_id', 'round_number', 'position'], 'open_play_schedule_matches_place_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('open_play_schedule_matches');
        Schema::dropIfExists('open_play_schedules');
    }
};
