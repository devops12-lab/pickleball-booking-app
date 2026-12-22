<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('open_play_matches', 'processed_at')) {
            Schema::table('open_play_matches', function (Blueprint $table): void {
                $table->timestamp('processed_at')->nullable()->after('ended_at');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('open_play_matches', 'processed_at')) {
            Schema::table('open_play_matches', function (Blueprint $table): void {
                $table->dropColumn('processed_at');
            });
        }
    }
};
