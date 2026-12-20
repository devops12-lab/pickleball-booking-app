<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('open_play_matches', function (Blueprint $table): void {
            // Set when the organizer calls an upcoming match while every court is busy.
            $table->timestamp('queued_next_at')->nullable()->after('called_at');
            $table->index(['open_play_session_id', 'queued_next_at']);
        });
    }

    public function down(): void
    {
        Schema::table('open_play_matches', function (Blueprint $table): void {
            $table->dropIndex(['open_play_session_id', 'queued_next_at']);
            $table->dropColumn('queued_next_at');
        });
    }
};
