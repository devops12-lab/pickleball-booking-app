<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // The court bookings an outside organizer's session or tournament is
        // played on. Events made before this table have no rows here and keep
        // working without a booking.
        Schema::create('event_court_bookings', function (Blueprint $table) {
            $table->id();
            $table->string('event_type', 20); // open_play | tournament
            $table->unsignedBigInteger('event_id');
            $table->foreignId('booking_id')->constrained('bookings')->cascadeOnDelete();
            $table->foreignId('court_id')->constrained('courts')->cascadeOnDelete();
            $table->timestamp('ended_at')->nullable();
            $table->timestamps();

            $table->unique(['event_type', 'event_id', 'booking_id']);
            $table->index(['booking_id', 'ended_at']);
            $table->index(['court_id', 'ended_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('event_court_bookings');
    }
};
