<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Session-management columns used by the Open Play v2 workflow.
     *
     * These columns existed in some local databases without a migration, so every
     * addition is guarded. On databases that already have them the migration is a
     * no-op; on fresh installs (and the test suite) it creates the full contract.
     */
    public function up(): void
    {
        Schema::table('open_play_sessions', function (Blueprint $table): void {
            if (! Schema::hasColumn('open_play_sessions', 'settings')) {
                $table->text('settings')->nullable();
            }
            if (! Schema::hasColumn('open_play_sessions', 'scoring_config')) {
                $table->text('scoring_config')->nullable();
            }
            if (! Schema::hasColumn('open_play_sessions', 'scoring_rules')) {
                $table->text('scoring_rules')->nullable();
            }
            if (! Schema::hasColumn('open_play_sessions', 'progression_config')) {
                $table->text('progression_config')->nullable();
            }
            if (! Schema::hasColumn('open_play_sessions', 'progression_state')) {
                $table->text('progression_state')->nullable();
            }
            if (! Schema::hasColumn('open_play_sessions', 'progression_rule')) {
                $table->string('progression_rule', 16)->default('none');
            }
            if (! Schema::hasColumn('open_play_sessions', 'team_mode')) {
                $table->string('team_mode', 16)->default('ad_hoc');
            }
            if (! Schema::hasColumn('open_play_sessions', 'rounds_planned')) {
                $table->unsignedInteger('rounds_planned')->nullable();
            }
            if (! Schema::hasColumn('open_play_sessions', 'round_count')) {
                $table->unsignedInteger('round_count')->nullable();
            }
            if (! Schema::hasColumn('open_play_sessions', 'current_round')) {
                $table->unsignedInteger('current_round')->default(1);
            }
            if (! Schema::hasColumn('open_play_sessions', 'require_score_verification')) {
                $table->boolean('require_score_verification')->default(false);
            }
            if (! Schema::hasColumn('open_play_sessions', 'started_at')) {
                $table->timestamp('started_at')->nullable();
            }
            if (! Schema::hasColumn('open_play_sessions', 'paused_at')) {
                $table->timestamp('paused_at')->nullable();
            }
            if (! Schema::hasColumn('open_play_sessions', 'completed_at')) {
                $table->timestamp('completed_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        $columns = [
            'settings',
            'scoring_config',
            'scoring_rules',
            'progression_config',
            'progression_state',
            'progression_rule',
            'team_mode',
            'rounds_planned',
            'round_count',
            'current_round',
            'require_score_verification',
            'started_at',
            'paused_at',
            'completed_at',
        ];

        Schema::table('open_play_sessions', function (Blueprint $table) use ($columns): void {
            $existing = array_values(array_filter(
                $columns,
                fn (string $column): bool => Schema::hasColumn('open_play_sessions', $column),
            ));

            if ($existing !== []) {
                $table->dropColumn($existing);
            }
        });
    }
};
