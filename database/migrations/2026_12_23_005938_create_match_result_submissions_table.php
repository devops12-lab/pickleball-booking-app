<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Keeps every score that disagreed with the recorded result, so a
     * conflicting submission is never lost or silently ignored.
     */
    public function up(): void
    {
        Schema::create('match_result_submissions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('open_play_match_id')->constrained('open_play_matches')->cascadeOnDelete();
            $table->foreignId('match_id')->nullable()->constrained('matches')->nullOnDelete();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('score', 100)->nullable();
            $table->unsignedTinyInteger('winner_side');
            $table->string('recorded_score', 100)->nullable();
            $table->unsignedTinyInteger('recorded_winner_side')->nullable();
            $table->string('status', 16)->default('pending');
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();

            $table->index(['open_play_match_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('match_result_submissions');
    }
};
