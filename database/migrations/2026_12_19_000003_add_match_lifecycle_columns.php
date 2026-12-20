<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('open_play_matches', function (Blueprint $table): void {
            $table->timestamp('called_at')->nullable()->after('ended_at');
            $table->timestamp('confirmed_at')->nullable()->after('called_at');
            $table->timestamp('confirmation_deadline')->nullable()->after('confirmed_at');
        });
    }

    public function down(): void
    {
        Schema::table('open_play_matches', function (Blueprint $table): void {
            $table->dropColumn(['called_at', 'confirmed_at', 'confirmation_deadline']);
        });
    }
};
