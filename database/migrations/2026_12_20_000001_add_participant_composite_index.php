<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('open_play_participants', function (Blueprint $table): void {
            $table->index(
                ['open_play_session_id', 'participant_state'],
                'participants_session_state_idx'
            );
        });
    }

    public function down(): void
    {
        Schema::table('open_play_participants', function (Blueprint $table): void {
            $table->dropIndex('participants_session_state_idx');
        });
    }
};
