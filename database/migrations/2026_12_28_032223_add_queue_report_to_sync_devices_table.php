<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What each device last reported about its offline queue, for the sync health screen.
 * Additive and reversible: nothing existing changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sync_devices', function (Blueprint $table): void {
            if (! Schema::hasColumn('sync_devices', 'pending_count')) {
                $table->unsignedInteger('pending_count')->nullable()->after('last_seen_at');
                $table->unsignedInteger('failed_count')->nullable()->after('pending_count');
                $table->unsignedInteger('conflict_count')->nullable()->after('failed_count');
                $table->timestamp('queue_reported_at')->nullable()->after('conflict_count');
            }
        });
    }

    public function down(): void
    {
        Schema::table('sync_devices', function (Blueprint $table): void {
            if (Schema::hasColumn('sync_devices', 'pending_count')) {
                $table->dropColumn(['pending_count', 'failed_count', 'conflict_count', 'queue_reported_at']);
            }
        });
    }
};
