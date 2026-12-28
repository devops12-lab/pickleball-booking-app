<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Who umpired which court, and when, for open play sessions and
     * tournaments. A row is ended, never overwritten, so replacing an umpire
     * keeps the record of the one before.
     */
    public function up(): void
    {
        Schema::create('umpire_assignments', function (Blueprint $table): void {
            $table->id();
            $table->string('event_type', 16);
            $table->unsignedBigInteger('event_id');
            $table->foreignId('court_id')->constrained('courts')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('ended_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 16)->default('active');
            $table->string('end_reason', 24)->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            // Set only while active, so a court can't have two umpires at once.
            $table->string('active_key', 64)->nullable()->unique();
            $table->timestamps();

            $table->index(['event_type', 'event_id', 'court_id']);
            $table->index(['user_id', 'status']);
        });

        Schema::table('app_notifications', function (Blueprint $table): void {
            // The same event sent twice makes one notification.
            $table->string('dedupe_key', 120)->nullable();
            $table->unique(['user_id', 'dedupe_key']);
        });

        $this->recordCurrentUmpires();
    }

    public function down(): void
    {
        Schema::table('app_notifications', function (Blueprint $table): void {
            $table->dropUnique(['user_id', 'dedupe_key']);
            $table->dropColumn('dedupe_key');
        });

        Schema::dropIfExists('umpire_assignments');
    }

    /**
     * Umpires already assigned in sessions that haven't finished keep their
     * courts. Who assigned them was never stored, so it stays empty.
     */
    private function recordCurrentUmpires(): void
    {
        DB::table('open_play_court_allocations')
            ->join('open_play_sessions', 'open_play_sessions.id', '=', 'open_play_court_allocations.open_play_session_id')
            ->join('users', 'users.id', '=', 'open_play_court_allocations.scorer_user_id')
            ->whereNotIn('open_play_sessions.status', ['completed', 'cancelled'])
            ->select([
                'open_play_court_allocations.id',
                'open_play_court_allocations.open_play_session_id',
                'open_play_court_allocations.court_id',
                'open_play_court_allocations.scorer_user_id',
                'open_play_court_allocations.updated_at',
            ])
            ->orderBy('open_play_court_allocations.id')
            ->chunk(200, function ($allocations): void {
                foreach ($allocations as $allocation) {
                    DB::table('umpire_assignments')->insertOrIgnore([
                        'event_type' => 'open_play',
                        'event_id' => $allocation->open_play_session_id,
                        'court_id' => $allocation->court_id,
                        'user_id' => $allocation->scorer_user_id,
                        'status' => 'active',
                        'started_at' => $allocation->updated_at,
                        'active_key' => "open_play:{$allocation->open_play_session_id}:{$allocation->court_id}",
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            });
    }
};
