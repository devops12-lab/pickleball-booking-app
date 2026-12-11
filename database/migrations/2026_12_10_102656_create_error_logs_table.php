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
        Schema::create('error_logs', function (Blueprint $table) {
            $table->id();
            // Copyable, human-shareable identifier for a single error occurrence.
            $table->ulid('public_id')->unique();
            $table->string('source', 16)->index(); // backend | frontend
            $table->string('level', 16)->index(); // error, critical, warning, info
            $table->text('message');
            $table->string('exception_class')->nullable();
            $table->string('file')->nullable();
            $table->unsignedInteger('line')->nullable();
            $table->longText('stack_trace')->nullable();
            $table->string('url')->nullable();
            $table->string('http_method', 10)->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->foreignId('user_id')->nullable()->index();
            $table->foreignId('tenant_id')->nullable()->index();
            $table->string('request_id', 64)->nullable()->index();
            // Stable hash of the error signature, used to group repeats of the same error.
            $table->string('fingerprint', 64)->index();
            $table->json('context')->nullable();
            $table->timestamp('occurred_at')->index();
            $table->timestamps();

            $table->index(['source', 'level']);
            $table->index(['fingerprint', 'occurred_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('error_logs');
    }
};
