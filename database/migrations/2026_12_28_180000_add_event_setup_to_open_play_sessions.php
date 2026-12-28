<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the creation steps ask for besides the basics: a cover, rules, the refund
 * policy, the fewest players, co-hosts, and which sessions repeat each other.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('open_play_sessions', function (Blueprint $table): void {
            $table->string('cover_path')->nullable();
            $table->text('rules')->nullable();
            $table->text('cancellation_policy')->nullable();
            $table->unsignedSmallInteger('min_participants')->nullable();
            // Sessions made by repeating one share it. Each still stands on its own.
            $table->uuid('series_id')->nullable()->index();
        });

        Schema::create('open_play_cohosts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('open_play_session_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('added_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['open_play_session_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('open_play_cohosts');

        Schema::table('open_play_sessions', function (Blueprint $table): void {
            $table->dropIndex(['series_id']);
            $table->dropColumn(['cover_path', 'rules', 'cancellation_policy', 'min_participants', 'series_id']);
        });
    }
};
