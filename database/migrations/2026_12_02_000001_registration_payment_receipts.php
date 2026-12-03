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
        // Players send a GCash or Maya screenshot with their session fee.
        Schema::table('open_play_fee_payments', function (Blueprint $table) {
            $table->longText('receipt_url')->nullable()->after('reference_number');
        });

        // Tournament entries keep the entry-fee screenshot until the organizer checks it.
        Schema::table('tournament_participants', function (Blueprint $table) {
            $table->longText('payment_receipt_url')->nullable()->after('payment_reference');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('tournament_participants', function (Blueprint $table) {
            $table->dropColumn('payment_receipt_url');
        });

        Schema::table('open_play_fee_payments', function (Blueprint $table) {
            $table->dropColumn('receipt_url');
        });
    }
};
