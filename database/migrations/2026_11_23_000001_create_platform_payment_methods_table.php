<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_payment_methods', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 100);
            $table->string('type', 30);
            $table->string('account_name', 150)->nullable();
            $table->string('account_number', 100)->nullable();
            $table->text('instructions')->nullable();
            $table->string('qr_image')->nullable();
            $table->boolean('is_active')->default(true)->index();
            $table->integer('sort_order')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_payment_methods');
    }
};
