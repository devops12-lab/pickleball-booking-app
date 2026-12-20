<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('open_play_dupr_submissions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('open_play_match_id')->constrained('open_play_matches')->cascadeOnDelete();
            $table->foreignId('game_match_id')->nullable()->constrained('matches')->nullOnDelete();
            $table->string('dupr_match_id', 64)->nullable();
            $table->string('status', 32)->default('pending');
            $table->json('payload')->nullable();
            $table->json('response')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->text('last_error')->nullable();
            $table->timestamps();

            $table->unique('open_play_match_id');
            $table->index('status');
        });

        Schema::table('player_profiles', function (Blueprint $table): void {
            $table->string('dupr_id', 32)->nullable()->after('avatar_frame');
        });

        Schema::table('open_play_sessions', function (Blueprint $table): void {
            $table->boolean('dupr_enabled')->default(false)->after('queue_config');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('open_play_dupr_submissions');

        Schema::table('player_profiles', function (Blueprint $table): void {
            $table->dropColumn('dupr_id');
        });

        Schema::table('open_play_sessions', function (Blueprint $table): void {
            $table->dropColumn('dupr_enabled');
        });
    }
};
