<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lets an event be hosted without a court booking: at a place that isn't on
 * CourtFlex, on courts the host names, or on a venue's courts once it approves.
 *
 * Existing rows keep their venue, courts and bookings.
 */
return new class extends Migration
{
    /**
     * SQLite rebuilds a table to change a column. Inside a transaction it can't
     * switch foreign keys off, and the rebuild would delete the rows that point here.
     */
    public $withinTransaction = false;

    public function up(): void
    {
        Schema::create('event_venues', function (Blueprint $table): void {
            $table->id();
            $table->string('event_type', 16); // open_play | tournament
            $table->unsignedBigInteger('event_id');
            $table->string('name', 120);
            $table->string('address');
            $table->string('barangay', 120)->nullable();
            $table->string('city', 120);
            $table->string('province', 120)->nullable();
            $table->string('country', 80)->default('Philippines');
            $table->decimal('latitude', 10, 8)->nullable();
            $table->decimal('longitude', 11, 8)->nullable();
            $table->string('map_url', 500)->nullable();
            $table->text('instructions')->nullable();
            $table->timestamps();

            $table->unique(['event_type', 'event_id']);
        });

        Schema::table('courts', function (Blueprint $table): void {
            // An event's own court belongs to no venue.
            $table->unsignedBigInteger('tenant_id')->nullable()->change();
            $table->unsignedBigInteger('facility_id')->nullable()->change();
        });

        Schema::table('courts', function (Blueprint $table): void {
            $table->string('event_type', 16)->nullable();
            $table->unsignedBigInteger('event_id')->nullable();
            $table->index(['event_type', 'event_id']);
        });

        foreach (['open_play_sessions', 'tournaments'] as $events) {
            Schema::table($events, function (Blueprint $table): void {
                $table->unsignedBigInteger('tenant_id')->nullable()->change();
            });

            Schema::table($events, function (Blueprint $table): void {
                $table->string('venue_mode', 16)->default('registered'); // registered | external
                // Null when no venue has to agree: its own event, a booking, or an outside place.
                $table->string('court_request_status', 16)->nullable(); // pending | approved | declined
                $table->string('court_request_reason', 500)->nullable();
                $table->index('court_request_status');
            });
        }
    }

    /**
     * The venue columns stay optional: events at outside places have no venue to
     * put back, and those rows must survive a rollback.
     */
    public function down(): void
    {
        foreach (['open_play_sessions', 'tournaments'] as $events) {
            Schema::table($events, function (Blueprint $table): void {
                $table->dropIndex(['court_request_status']);
                $table->dropColumn(['venue_mode', 'court_request_status', 'court_request_reason']);
            });
        }

        Schema::table('courts', function (Blueprint $table): void {
            $table->dropIndex(['event_type', 'event_id']);
            $table->dropColumn(['event_type', 'event_id']);
        });

        Schema::dropIfExists('event_venues');
    }
};
