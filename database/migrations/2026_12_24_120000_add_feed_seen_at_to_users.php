<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations. When each person last opened the community feed,
     * for the count of new posts beside the Feed tab. It starts empty.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->timestamp('feed_seen_at')->nullable()->after('last_active_at');
        });
    }

    /**
     * Reverse the migrations. Rolling back forgets when people last opened the feed.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('feed_seen_at');
        });
    }
};
