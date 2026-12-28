<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations. Every change is an addition: existing ratings,
     * history and sessions keep their values.
     */
    public function up(): void
    {
        // Rated matches a player needs before their rating moves and they are
        // ranked. Separate from `provisional_matches`, which sets how fast a
        // new player's rating moves.
        Schema::table('rating_rules', function (Blueprint $table): void {
            $table->unsignedTinyInteger('minimum_matches')->default(2)->after('provisional_matches');
        });

        // Older rows keep result, eligible and reason empty: they were written
        // before the rule. A corrected result adds a new revision instead of
        // editing the history, so a match can be rated once per revision.
        Schema::table('match_rating_changes', function (Blueprint $table): void {
            $table->unsignedSmallInteger('revision')->default(0)->after('kind');
            $table->string('result', 4)->nullable()->after('new_rating'); // win | loss
            $table->boolean('eligible')->nullable()->after('result');
            $table->string('reason', 32)->nullable()->after('eligible'); // rated | qualifying | voided | corrected
            $table->foreignId('reversal_of_id')->nullable()->after('reason')
                ->constrained('match_rating_changes')->nullOnDelete();
        });

        // The new key starts with match_id too, so MySQL keeps an index for the
        // match foreign key while the old key is replaced.
        Schema::table('match_rating_changes', function (Blueprint $table): void {
            $table->unique(['match_id', 'player_id', 'type', 'kind', 'revision'], 'match_rating_changes_revision_unique');
        });

        Schema::table('match_rating_changes', function (Blueprint $table): void {
            $table->dropUnique(['match_id', 'player_id', 'type', 'kind']);
        });

        Schema::table('open_play_sessions', function (Blueprint $table): void {
            $table->boolean('is_ranked')->default(false)->after('dupr_enabled');
        });
    }

    /**
     * Reverse the migrations. Rolling back loses each change's result and
     * reason, the history rows of corrected results, and which sessions
     * counted toward rankings. Ratings themselves are not changed.
     */
    public function down(): void
    {
        Schema::table('open_play_sessions', function (Blueprint $table): void {
            $table->dropColumn('is_ranked');
        });

        // Corrections are the only rows above revision 0. They must go before
        // the one-row-per-match key can come back.
        DB::table('match_rating_changes')->where('revision', '>', 0)->delete();

        Schema::table('match_rating_changes', function (Blueprint $table): void {
            $table->unique(['match_id', 'player_id', 'type', 'kind']);
        });

        Schema::table('match_rating_changes', function (Blueprint $table): void {
            $table->dropUnique('match_rating_changes_revision_unique');
            $table->dropForeign(['reversal_of_id']);
            $table->dropColumn(['revision', 'result', 'eligible', 'reason', 'reversal_of_id']);
        });

        Schema::table('rating_rules', function (Blueprint $table): void {
            $table->dropColumn('minimum_matches');
        });
    }
};
