<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations. `visibility` on a session has only ever covered its
     * live board, so who can find and open the session gets its own column.
     * Every session made before this stays listed exactly as it was.
     */
    public function up(): void
    {
        Schema::table('open_play_sessions', function (Blueprint $table): void {
            $table->string('access', 16)->default('public');

            $table->index(['access', 'status', 'starts_at'], 'open_play_discovery_index');
        });

        Schema::table('tournaments', function (Blueprint $table): void {
            $table->index(['visibility', 'status', 'starts_at'], 'tournament_discovery_index');
        });

        Schema::create('event_invites', function (Blueprint $table): void {
            $table->id();
            $table->string('event_type', 16);
            $table->unsignedBigInteger('event_id');
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            // invite: the host picked this person. link: they opened the event's link.
            $table->string('source', 16)->default('invite');
            $table->foreignId('invited_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['event_type', 'event_id', 'user_id']);
        });
    }

    /**
     * Reverse the migrations. Link-only and private sessions become listed
     * again, because the older code has no way to hide them.
     */
    public function down(): void
    {
        Schema::dropIfExists('event_invites');

        Schema::table('tournaments', function (Blueprint $table): void {
            $table->dropIndex('tournament_discovery_index');
        });

        Schema::table('open_play_sessions', function (Blueprint $table): void {
            $table->dropIndex('open_play_discovery_index');
            $table->dropColumn('access');
        });
    }
};
