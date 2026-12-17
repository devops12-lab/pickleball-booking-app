<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tournaments', function (Blueprint $table): void {
            if (! Schema::hasColumn('tournaments', 'visibility')) {
                $table->string('visibility', 16)->default('public');
            }
            if (! Schema::hasColumn('tournaments', 'share_token')) {
                $table->string('share_token', 64)->nullable()->unique();
            }
            if (! Schema::hasColumn('tournaments', 'published_at')) {
                $table->timestamp('published_at')->nullable();
            }
            if (! Schema::hasColumn('tournaments', 'seeding_mode')) {
                $table->string('seeding_mode', 16)->default('rating');
            }
        });

        Schema::table('tournament_matches', function (Blueprint $table): void {
            if (! Schema::hasColumn('tournament_matches', 'bracket_side')) {
                $table->string('bracket_side', 16)->default('winners');
            }
            if (! Schema::hasColumn('tournament_matches', 'round_name')) {
                $table->string('round_name', 64)->nullable();
            }
            if (! Schema::hasColumn('tournament_matches', 'loser_next_match_id')) {
                $table->unsignedBigInteger('loser_next_match_id')->nullable()->index();
            }
            if (! Schema::hasColumn('tournament_matches', 'loser_next_side')) {
                $table->unsignedTinyInteger('loser_next_side')->nullable();
            }
            if (! Schema::hasColumn('tournament_matches', 'dispute_reason')) {
                $table->text('dispute_reason')->nullable();
            }
            if (! Schema::hasColumn('tournament_matches', 'disputed_by')) {
                $table->unsignedBigInteger('disputed_by')->nullable();
            }
            if (! Schema::hasColumn('tournament_matches', 'disputed_at')) {
                $table->timestamp('disputed_at')->nullable();
            }
        });

        Schema::table('open_play_sessions', function (Blueprint $table): void {
            if (! Schema::hasColumn('open_play_sessions', 'slug')) {
                $table->string('slug', 120)->nullable()->unique();
            }
            if (! Schema::hasColumn('open_play_sessions', 'match_format')) {
                $table->string('match_format', 32)->default('random');
            }
            if (! Schema::hasColumn('open_play_sessions', 'play_mode')) {
                $table->string('play_mode', 16)->default('doubles');
            }
            if (! Schema::hasColumn('open_play_sessions', 'visibility')) {
                $table->string('visibility', 16)->default('private');
            }
            if (! Schema::hasColumn('open_play_sessions', 'share_token')) {
                $table->string('share_token', 64)->nullable()->unique();
            }
            if (! Schema::hasColumn('open_play_sessions', 'published_at')) {
                $table->timestamp('published_at')->nullable();
            }
        });

        Schema::create('open_play_matches', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('open_play_session_id')->constrained('open_play_sessions')->cascadeOnDelete();
            $table->foreignId('court_id')->nullable()->constrained('courts')->nullOnDelete();
            $table->unsignedBigInteger('match_id')->nullable()->index();
            $table->unsignedInteger('round_number')->default(1);
            $table->unsignedInteger('match_number')->default(1);
            $table->unsignedInteger('court_tier')->default(1);
            $table->json('team_a');
            $table->json('team_b');
            $table->string('score', 64)->nullable();
            $table->unsignedTinyInteger('winner_side')->nullable();
            $table->string('status', 24)->default('scheduled');
            $table->timestamp('started_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->index(['open_play_session_id', 'round_number']);
            $table->index(['open_play_session_id', 'status']);
        });

        Schema::create('open_play_rotation_history', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('open_play_session_id')->constrained('open_play_sessions')->cascadeOnDelete();
            $table->unsignedBigInteger('participant_a_id');
            $table->unsignedBigInteger('participant_b_id');
            $table->string('relation_type', 16);
            $table->unsignedInteger('times_played')->default(1);
            $table->timestamps();

            $table->unique(
                ['open_play_session_id', 'participant_a_id', 'participant_b_id', 'relation_type'],
                'op_rot_hist_unique'
            );
        });

        Schema::create('match_result_audits', function (Blueprint $table): void {
            $table->id();
            $table->string('entity_type', 32);
            $table->unsignedBigInteger('entity_id');
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 32);
            $table->json('previous_state')->nullable();
            $table->json('new_state')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['entity_type', 'entity_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('match_result_audits');
        Schema::dropIfExists('open_play_rotation_history');
        Schema::dropIfExists('open_play_matches');

        Schema::table('open_play_sessions', function (Blueprint $table): void {
            $cols = array_values(array_filter(
                ['slug', 'match_format', 'play_mode', 'visibility', 'share_token', 'published_at'],
                fn (string $c): bool => Schema::hasColumn('open_play_sessions', $c)
            ));
            if ($cols !== []) {
                $table->dropColumn($cols);
            }
        });

        Schema::table('tournament_matches', function (Blueprint $table): void {
            $cols = array_values(array_filter(
                ['bracket_side', 'round_name', 'loser_next_match_id', 'loser_next_side', 'dispute_reason', 'disputed_by', 'disputed_at'],
                fn (string $c): bool => Schema::hasColumn('tournament_matches', $c)
            ));
            if ($cols !== []) {
                $table->dropColumn($cols);
            }
        });

        Schema::table('tournaments', function (Blueprint $table): void {
            $cols = array_values(array_filter(
                ['visibility', 'share_token', 'published_at', 'seeding_mode'],
                fn (string $c): bool => Schema::hasColumn('tournaments', $c)
            ));
            if ($cols !== []) {
                $table->dropColumn($cols);
            }
        });
    }
};
