<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Hosts can approve who joins, take guests without an account, offer an open spot
 * to the waitlist for a while, and set how long a player has to pay. Receipts move
 * from the row itself to a file on the private disk.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('open_play_participants', function (Blueprint $table): void {
            // A guest has no account, only a name.
            $table->unsignedBigInteger('user_id')->nullable()->change();
        });

        Schema::table('open_play_participants', function (Blueprint $table): void {
            $table->string('guest_name', 80)->nullable();
            // The player who brought the guest, and who pays for them.
            $table->foreignId('invited_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('substitute_for_id')->nullable();
            $table->timestamp('requested_at')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            // Shown to the player: why they were declined, removed or lost their spot.
            $table->string('decision_reason', 300)->nullable();
            $table->timestamp('offered_at')->nullable();
            $table->timestamp('offer_expires_at')->nullable()->index();
            $table->timestamp('payment_due_at')->nullable()->index();
        });

        Schema::table('open_play_fee_payments', function (Blueprint $table): void {
            $table->string('receipt_path')->nullable();
            $table->string('rejection_reason', 300)->nullable();
        });

        Schema::table('tournament_participants', function (Blueprint $table): void {
            $table->string('payment_receipt_path')->nullable();
        });
    }

    /** `user_id` stays nullable: guests may already be saved, and nothing else depends on it. */
    public function down(): void
    {
        Schema::table('tournament_participants', function (Blueprint $table): void {
            $table->dropColumn('payment_receipt_path');
        });

        Schema::table('open_play_fee_payments', function (Blueprint $table): void {
            $table->dropColumn(['receipt_path', 'rejection_reason']);
        });

        Schema::table('open_play_participants', function (Blueprint $table): void {
            $table->dropForeign(['invited_by']);
            $table->dropForeign(['decided_by']);
            $table->dropIndex(['offer_expires_at']);
            $table->dropIndex(['payment_due_at']);
            $table->dropColumn([
                'guest_name', 'invited_by', 'substitute_for_id', 'requested_at', 'decided_at', 'decided_by',
                'decision_reason', 'offered_at', 'offer_expires_at', 'payment_due_at',
            ]);
        });
    }
};
