<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations. One row per email CourtFlex decided to send, keyed
     * by what it is about, so a retried request, a second scheduler run or
     * a saved-again record never sends the same email twice.
     */
    public function up(): void
    {
        Schema::create('email_dispatches', function (Blueprint $table): void {
            $table->id();
            $table->string('dedupe_key', 191)->unique();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['user_id', 'created_at']);
        });
    }

    /**
     * Reverse the migrations. Without the table, a reminder already sent
     * could be sent again.
     */
    public function down(): void
    {
        Schema::dropIfExists('email_dispatches');
    }
};
