<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tournament categories become divisions with their own entry rules, format and
 * draw. A category without a format stays the plain label it is today, so
 * existing tournaments don't change.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tournament_categories', function (Blueprint $table): void {
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->string('match_type', 16)->nullable();
            $table->string('gender_rule', 16)->default('open'); // open, men, women, mixed
            $table->json('levels')->nullable(); // Null takes every level.
            $table->unsignedInteger('min_rating')->nullable();
            $table->unsignedInteger('max_rating')->nullable();
            $table->string('format', 32)->nullable(); // Null means a plain label, not a division.
            $table->unsignedTinyInteger('pools')->nullable();
            $table->unsignedSmallInteger('capacity')->nullable();
            $table->decimal('entry_fee', 10, 2)->nullable(); // Null follows the tournament.
            $table->json('game')->nullable(); // Null follows the tournament.
            $table->boolean('grand_final_reset')->default(true);
            $table->string('status', 24)->default('registration');
            $table->string('cancel_reason', 500)->nullable();
            // Plain columns: adding a foreign key makes SQLite rebuild the table.
            $table->unsignedBigInteger('champion_participant_id')->nullable();
            $table->unsignedBigInteger('runner_up_participant_id')->nullable();
            $table->unsignedBigInteger('third_place_participant_id')->nullable();
        });

        Schema::table('tournaments', function (Blueprint $table): void {
            $table->json('court_rules')->nullable(); // Null uses every court for everything.
            $table->boolean('grand_final_reset')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('tournaments', function (Blueprint $table): void {
            $table->dropColumn(['court_rules', 'grand_final_reset']);
        });

        Schema::table('tournament_categories', function (Blueprint $table): void {
            $table->dropColumn([
                'sort_order', 'match_type', 'gender_rule', 'levels', 'min_rating', 'max_rating', 'format', 'pools',
                'capacity', 'entry_fee', 'game', 'grand_final_reset', 'status', 'cancel_reason',
                'champion_participant_id', 'runner_up_participant_id', 'third_place_participant_id',
            ]);
        });
    }
};
