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
        // Player-submitted session fees wait here until the host confirms the money.
        Schema::table('open_play_fee_payments', function (Blueprint $table) {
            $table->string('status')->default('confirmed')->after('method');
            $table->index('status');
        });

        // Tournament entries hold the player's channel and reference until confirmed.
        Schema::table('tournament_participants', function (Blueprint $table) {
            $table->string('payment_method')->nullable()->after('status');
            $table->string('payment_reference')->nullable()->after('payment_method');
            $table->string('payment_status')->default('none')->after('payment_reference');
            $table->index('payment_status');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('tournament_participants', function (Blueprint $table) {
            $table->dropIndex(['payment_status']);
            $table->dropColumn(['payment_method', 'payment_reference', 'payment_status']);
        });

        Schema::table('open_play_fee_payments', function (Blueprint $table) {
            $table->dropIndex(['status']);
            $table->dropColumn('status');
        });
    }
};
