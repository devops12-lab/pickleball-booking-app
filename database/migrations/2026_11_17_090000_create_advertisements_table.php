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
        Schema::create('advertisements', function (Blueprint $table) {
            $table->id();
            $table->string('title', 80);
            $table->string('tagline', 160)->nullable();
            // Who is advertising, shown as the sponsor line on the banner.
            $table->string('advertiser', 80)->nullable();
            // A stored upload path ("advertisements/xyz.jpg") or a full image URL.
            $table->string('image_path', 500);
            $table->string('link_url', 500)->nullable();
            $table->string('cta_label', 40)->default('Learn more');
            $table->boolean('is_active')->default(true)->index();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamp('starts_at')->index();
            $table->timestamp('ends_at')->nullable()->index();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('advertisements');
    }
};
