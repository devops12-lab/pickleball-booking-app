<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('open_play_participants', function (Blueprint $table): void {
            $table->decimal('fairness_score', 8, 4)->nullable()->after('participant_state');
            $table->unsignedInteger('consecutive_sits')->default(0)->after('fairness_score');
            $table->timestamp('last_played_at')->nullable()->after('consecutive_sits');
            $table->unsignedInteger('unique_partners_count')->default(0)->after('last_played_at');
            $table->unsignedInteger('unique_opponents_count')->default(0)->after('unique_partners_count');

            $table->index('fairness_score');
        });

        Schema::table('open_play_sessions', function (Blueprint $table): void {
            $table->json('queue_config')->nullable()->after('queue_version');
        });
    }

    public function down(): void
    {
        Schema::table('open_play_sessions', function (Blueprint $table): void {
            $table->dropColumn('queue_config');
        });

        Schema::table('open_play_participants', function (Blueprint $table): void {
            $table->dropIndex(['fairness_score']);
            $table->dropColumn([
                'fairness_score',
                'consecutive_sits',
                'last_played_at',
                'unique_partners_count',
                'unique_opponents_count',
            ]);
        });
    }
};
