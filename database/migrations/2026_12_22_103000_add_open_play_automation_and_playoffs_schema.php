<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('open_play_sessions', function (Blueprint $table): void {
            if (! Schema::hasColumn('open_play_sessions', 'automation_mode')) {
                $table->string('automation_mode', 20)->default('full_auto')->after('team_mode');
            }
            if (! Schema::hasColumn('open_play_sessions', 'automation_paused')) {
                $table->boolean('automation_paused')->default(false)->after('automation_mode');
            }
            if (! Schema::hasColumn('open_play_sessions', 'competition_stage')) {
                $table->string('competition_stage', 30)->default('qualifying')->after('automation_paused');
            }
            if (! Schema::hasColumn('open_play_sessions', 'playoff_config')) {
                $table->json('playoff_config')->nullable()->after('progression_config');
            }
            if (! Schema::hasColumn('open_play_sessions', 'min_qualifying_games')) {
                $table->unsignedSmallInteger('min_qualifying_games')->nullable()->after('rounds_planned');
            }
            if (! Schema::hasColumn('open_play_sessions', 'max_qualifying_games')) {
                $table->unsignedSmallInteger('max_qualifying_games')->nullable()->after('min_qualifying_games');
            }
            if (! Schema::hasColumn('open_play_sessions', 'max_consecutive_games')) {
                $table->unsignedSmallInteger('max_consecutive_games')->nullable()->after('max_qualifying_games');
            }
            if (! Schema::hasColumn('open_play_sessions', 'min_rest_minutes')) {
                $table->unsignedSmallInteger('min_rest_minutes')->default(0)->after('max_consecutive_games');
            }
        });

        Schema::table('open_play_participants', function (Blueprint $table): void {
            if (! Schema::hasColumn('open_play_participants', 'consecutive_games')) {
                $table->unsignedSmallInteger('consecutive_games')->default(0)->after('consecutive_sits');
            }
            if (! Schema::hasColumn('open_play_participants', 'rest_until')) {
                $table->timestamp('rest_until')->nullable()->after('last_played_at');
            }
        });

        Schema::table('open_play_teams', function (Blueprint $table): void {
            if (! Schema::hasColumn('open_play_teams', 'is_playoff_team')) {
                $table->boolean('is_playoff_team')->default(false)->after('seed');
            }
            if (! Schema::hasColumn('open_play_teams', 'eliminated_at')) {
                $table->timestamp('eliminated_at')->nullable()->after('status');
            }
        });

        Schema::table('open_play_matches', function (Blueprint $table): void {
            if (! Schema::hasColumn('open_play_matches', 'stage')) {
                $table->string('stage', 20)->default('qualifying')->after('round_number');
            }
            if (! Schema::hasColumn('open_play_matches', 'bracket_side')) {
                $table->string('bracket_side', 20)->nullable()->after('stage');
            }
            if (! Schema::hasColumn('open_play_matches', 'round_name')) {
                $table->string('round_name', 60)->nullable()->after('bracket_side');
            }
            if (! Schema::hasColumn('open_play_matches', 'slot_index')) {
                $table->unsignedSmallInteger('slot_index')->nullable()->after('round_name');
            }
            if (! Schema::hasColumn('open_play_matches', 'team_a_playoff_id')) {
                $table->foreignId('team_a_playoff_id')->nullable()->after('team_b')
                    ->constrained('open_play_teams')->nullOnDelete();
            }
            if (! Schema::hasColumn('open_play_matches', 'team_b_playoff_id')) {
                $table->foreignId('team_b_playoff_id')->nullable()->after('team_a_playoff_id')
                    ->constrained('open_play_teams')->nullOnDelete();
            }
            if (! Schema::hasColumn('open_play_matches', 'winner_next_match_id')) {
                $table->foreignId('winner_next_match_id')->nullable()->after('winner_side')
                    ->constrained('open_play_matches')->nullOnDelete();
            }
            if (! Schema::hasColumn('open_play_matches', 'winner_next_side')) {
                $table->unsignedTinyInteger('winner_next_side')->nullable()->after('winner_next_match_id');
            }
            if (! Schema::hasColumn('open_play_matches', 'loser_next_match_id')) {
                $table->foreignId('loser_next_match_id')->nullable()->after('winner_next_side')
                    ->constrained('open_play_matches')->nullOnDelete();
            }
            if (! Schema::hasColumn('open_play_matches', 'loser_next_side')) {
                $table->unsignedTinyInteger('loser_next_side')->nullable()->after('loser_next_match_id');
            }
            if (! Schema::hasColumn('open_play_matches', 'is_bye')) {
                $table->boolean('is_bye')->default(false)->after('loser_next_side');
            }
            if (! Schema::hasColumn('open_play_matches', 'proposed_at')) {
                $table->timestamp('proposed_at')->nullable()->after('called_at');
            }

            $table->index(['open_play_session_id', 'stage', 'status'], 'opm_session_stage_status_idx');
        });

        if (! Schema::hasTable('open_play_qualification_snapshots')) {
            Schema::create('open_play_qualification_snapshots', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('open_play_session_id')
                    ->constrained('open_play_sessions')
                    ->cascadeOnDelete();
                $table->foreignId('frozen_by')->nullable()->constrained('users')->nullOnDelete();
                $table->json('tiebreaker_policy');
                $table->json('standings_snapshot');
                $table->json('qualified_ids');
                $table->unsignedSmallInteger('qualify_count');
                $table->string('pairing_strategy', 30)->nullable();
                $table->timestamp('frozen_at');
                $table->timestamps();

                $table->index(['open_play_session_id', 'frozen_at'], 'opqs_session_frozen_idx');
            });
        }

        if (! Schema::hasTable('open_play_automation_logs')) {
            Schema::create('open_play_automation_logs', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('open_play_session_id')
                    ->constrained('open_play_sessions')
                    ->cascadeOnDelete();
                $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('action', 60);
                $table->string('stage', 30)->nullable();
                $table->json('payload')->nullable();
                $table->timestamp('created_at')->useCurrent();

                $table->index(['open_play_session_id', 'created_at'], 'opal_session_created_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('open_play_automation_logs');
        Schema::dropIfExists('open_play_qualification_snapshots');

        Schema::table('open_play_matches', function (Blueprint $table): void {
            $table->dropIndex('opm_session_stage_status_idx');
            $table->dropConstrainedForeignId('loser_next_match_id');
            $table->dropConstrainedForeignId('winner_next_match_id');
            $table->dropConstrainedForeignId('team_b_playoff_id');
            $table->dropConstrainedForeignId('team_a_playoff_id');
            $table->dropColumn([
                'stage',
                'bracket_side',
                'round_name',
                'slot_index',
                'winner_next_side',
                'loser_next_side',
                'is_bye',
                'proposed_at',
            ]);
        });

        Schema::table('open_play_teams', function (Blueprint $table): void {
            $table->dropColumn(['is_playoff_team', 'eliminated_at']);
        });

        Schema::table('open_play_participants', function (Blueprint $table): void {
            $table->dropColumn(['consecutive_games', 'rest_until']);
        });

        Schema::table('open_play_sessions', function (Blueprint $table): void {
            $table->dropColumn([
                'automation_mode',
                'automation_paused',
                'competition_stage',
                'playoff_config',
                'min_qualifying_games',
                'max_qualifying_games',
                'max_consecutive_games',
                'min_rest_minutes',
            ]);
        });
    }
};
