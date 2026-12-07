<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Payment channels an organizer accepts for the open play sessions and
     * tournaments they host. One list per organizer account, independent of
     * the venue's own channels.
     */
    public function up(): void
    {
        Schema::create('organizer_payment_methods', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('name', 100);
            $table->string('type'); // cash, gcash, maya, qrph, bank_transfer, other
            $table->string('account_name')->nullable();
            $table->string('account_number', 100)->nullable();
            $table->text('instructions')->nullable();
            $table->string('qr_image')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['user_id', 'is_active']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('organizer_payment_methods');
    }
};
