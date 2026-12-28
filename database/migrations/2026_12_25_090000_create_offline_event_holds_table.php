<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations. Which device runs an open play session or tournament
     * while it may be offline: only that device may change the event's queue,
     * matches, courts and bracket. A hold is ended, never overwritten, so a
     * take-over keeps the record of the device before.
     */
    public function up(): void
    {
        Schema::create('offline_event_holds', function (Blueprint $table): void {
            $table->id();
            $table->string('event_type', 16);
            $table->unsignedBigInteger('event_id');
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('device_id', 64);
            $table->string('device_label', 80)->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('released_at')->nullable();
            $table->string('end_reason', 24)->nullable();
            $table->foreignId('ended_by')->nullable()->constrained('users')->nullOnDelete();
            // Set only while the hold is live, so an event can't have two holders at once.
            $table->string('active_key', 64)->nullable()->unique();
            $table->timestamps();

            $table->index(['event_type', 'event_id']);
            $table->index(['user_id', 'device_id']);
        });
    }

    /**
     * Reverse the migrations. Rolling back forgets which device held each event.
     */
    public function down(): void
    {
        Schema::dropIfExists('offline_event_holds');
    }
};
