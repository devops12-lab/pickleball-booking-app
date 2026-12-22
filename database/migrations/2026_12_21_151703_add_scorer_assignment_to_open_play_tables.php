<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('open_play_court_allocations')) {
            Schema::table('open_play_court_allocations', function (Blueprint $table): void {
                if (! Schema::hasColumn('open_play_court_allocations', 'scoring_mode')) {
                    $table->string('scoring_mode', 20)->default('live_scorer')->after('current_match_id');
                }
                if (! Schema::hasColumn('open_play_court_allocations', 'scorer_user_id')) {
                    $table->foreignId('scorer_user_id')->nullable()->after('scoring_mode')->constrained('users')->nullOnDelete();
                }
                if (! Schema::hasColumn('open_play_court_allocations', 'scorer_tag')) {
                    $table->string('scorer_tag', 80)->nullable()->after('scorer_user_id');
                }
            });
        }

        if (Schema::hasTable('open_play_matches')) {
            Schema::table('open_play_matches', function (Blueprint $table): void {
                if (! Schema::hasColumn('open_play_matches', 'scoring_mode')) {
                    $table->string('scoring_mode', 20)->default('live_scorer')->after('match_id');
                }
                if (! Schema::hasColumn('open_play_matches', 'scorer_user_id')) {
                    $table->foreignId('scorer_user_id')->nullable()->after('scoring_mode')->constrained('users')->nullOnDelete();
                }
                if (! Schema::hasColumn('open_play_matches', 'scorer_tag')) {
                    $table->string('scorer_tag', 80)->nullable()->after('scorer_user_id');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('open_play_court_allocations')) {
            Schema::table('open_play_court_allocations', function (Blueprint $table): void {
                if (Schema::hasColumn('open_play_court_allocations', 'scorer_user_id')) {
                    $table->dropConstrainedForeignId('scorer_user_id');
                }
                if (Schema::hasColumn('open_play_court_allocations', 'scorer_tag')) {
                    $table->dropColumn('scorer_tag');
                }
                if (Schema::hasColumn('open_play_court_allocations', 'scoring_mode')) {
                    $table->dropColumn('scoring_mode');
                }
            });
        }

        if (Schema::hasTable('open_play_matches')) {
            Schema::table('open_play_matches', function (Blueprint $table): void {
                if (Schema::hasColumn('open_play_matches', 'scorer_user_id')) {
                    $table->dropConstrainedForeignId('scorer_user_id');
                }
                if (Schema::hasColumn('open_play_matches', 'scorer_tag')) {
                    $table->dropColumn('scorer_tag');
                }
                if (Schema::hasColumn('open_play_matches', 'scoring_mode')) {
                    $table->dropColumn('scoring_mode');
                }
            });
        }
    }
};
