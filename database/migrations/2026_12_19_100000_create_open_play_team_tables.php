<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Fixed-partner team tables for Open Play v2.
     *
     * Some local databases already created these tables without a migration,
     * so every create is guarded. On databases that already have them the
     * migration is a no-op; on fresh installs (and the test suite) it creates
     * the full contract.
     */
    public function up(): void
    {
        if (! Schema::hasTable('open_play_teams')) {
            Schema::create('open_play_teams', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('open_play_session_id')
                    ->constrained('open_play_sessions')
                    ->cascadeOnDelete();
                $table->string('name');
                $table->unsignedInteger('seed')->nullable();
                $table->string('status', 16)->default('active');
                $table->unsignedInteger('version')->default(1);
                $table->timestamps();

                $table->unique(['open_play_session_id', 'name'], 'op_teams_session_name_unique');
                $table->index('status', 'open_play_teams_status_index');
            });
        }

        if (! Schema::hasTable('open_play_team_members')) {
            Schema::create('open_play_team_members', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('open_play_team_id')
                    ->constrained('open_play_teams')
                    ->cascadeOnDelete();
                $table->foreignId('open_play_participant_id')
                    ->constrained('open_play_participants')
                    ->cascadeOnDelete();
                $table->timestamps();

                $table->unique(
                    ['open_play_team_id', 'open_play_participant_id'],
                    'op_team_members_unique',
                );
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('open_play_team_members');
        Schema::dropIfExists('open_play_teams');
    }
};
