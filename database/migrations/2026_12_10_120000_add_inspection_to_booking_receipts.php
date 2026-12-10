<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The text read from a receipt screenshot and the automated check's verdict are
 * kept next to the image so staff can see what the player's phone actually read
 * before they approve it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('booking_receipts', function (Blueprint $table): void {
            $table->text('receipt_text')->nullable()->after('reference_number');
            $table->json('inspection')->nullable()->after('receipt_text');
        });
    }

    public function down(): void
    {
        Schema::table('booking_receipts', function (Blueprint $table): void {
            $table->dropColumn(['receipt_text', 'inspection']);
        });
    }
};
