<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations. When each account last used CourtFlex, for the
     * Admin's user lists. It starts empty and fills in as people return.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->timestamp('last_active_at')->nullable()->after('remember_token');
            $table->index('last_active_at');
            $table->index('created_at');
        });
    }

    /**
     * Reverse the migrations. Rolling back forgets when people were last active.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropIndex(['last_active_at']);
            $table->dropIndex(['created_at']);
            $table->dropColumn('last_active_at');
        });
    }
};
