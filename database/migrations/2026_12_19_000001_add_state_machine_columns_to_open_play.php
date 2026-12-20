<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('open_play_participants', function (Blueprint $table): void {
            // Nullable on purpose: the model accessor derives the state from the
            // legacy status/queue_state columns for rows created before this column existed.
            $table->string('participant_state', 32)->nullable()->after('queue_state');
            $table->index('participant_state');
        });

        DB::statement(<<<'SQL'
            UPDATE open_play_participants
            SET participant_state = CASE
                WHEN status IN ('cancelled', 'no_show') THEN 'withdrawn'
                WHEN status = 'completed' THEN 'checked_out'
                WHEN queue_state = 'waiting' THEN 'waiting'
                WHEN queue_state = 'playing' THEN 'playing'
                WHEN queue_state = 'resting' THEN 'resting'
                WHEN status = 'checked_in' THEN 'checked_in'
                WHEN status = 'waitlisted' THEN 'waitlisted'
                ELSE 'registered'
            END
            WHERE participant_state IS NULL
        SQL);

        Schema::create('open_play_court_allocations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('open_play_session_id')->constrained('open_play_sessions')->cascadeOnDelete();
            $table->foreignId('court_id')->constrained('courts')->cascadeOnDelete();
            $table->string('status', 24)->default('available');
            $table->foreignId('current_match_id')->nullable()->constrained('open_play_matches')->nullOnDelete();
            $table->timestamp('reserved_at')->nullable();
            $table->timestamp('assigned_at')->nullable();
            $table->timestamp('released_at')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['open_play_session_id', 'court_id']);
            $table->index(['open_play_session_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('open_play_court_allocations');

        Schema::table('open_play_participants', function (Blueprint $table): void {
            $table->dropIndex(['participant_state']);
            $table->dropColumn('participant_state');
        });
    }
};
