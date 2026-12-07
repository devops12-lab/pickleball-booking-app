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
        if (Schema::hasTable('email_delivery_logs')) {
            return;
        }

        Schema::create('email_delivery_logs', function (Blueprint $table): void {
            $table->id();
            $table->string('correlation_id', 100)->index();
            $table->string('message_id', 255)->nullable()->index();
            $table->string('recipient', 255)->index();
            $table->string('subject', 255);
            $table->string('provider', 64)->index();
            $table->unsignedSmallInteger('attempt')->default(1);
            $table->string('status', 32)->index(); // sent, failed, ambiguous
            $table->string('failure_category', 32)->nullable()->index();
            $table->text('failure_reason')->nullable();
            $table->timestamp('attempted_at')->index();
            $table->timestamps();

            $table->index(['correlation_id', 'status']);
            $table->index(['provider', 'status', 'attempted_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('email_delivery_logs');
    }
};
