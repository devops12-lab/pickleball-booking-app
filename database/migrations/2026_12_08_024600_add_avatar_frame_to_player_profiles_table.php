<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('player_profiles', 'avatar_frame')) {
            Schema::table('player_profiles', function (Blueprint $table): void {
                $table->string('avatar_frame', 32)->nullable()->after('avatar_style');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('player_profiles', 'avatar_frame')) {
            Schema::table('player_profiles', function (Blueprint $table): void {
                $table->dropColumn('avatar_frame');
            });
        }
    }
};
