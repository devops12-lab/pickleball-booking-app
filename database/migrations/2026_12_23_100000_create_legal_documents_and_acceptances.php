<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Version-controlled legal documents. One row per published or draft
        // version; published rows are immutable history for acceptances.
        Schema::create('legal_documents', function (Blueprint $table): void {
            $table->id();
            $table->string('type', 32); // privacy_policy | terms_and_conditions
            $table->unsignedInteger('version');
            $table->string('title');
            $table->longText('content'); // sanitized HTML
            $table->string('status', 16)->default('draft'); // draft | published
            $table->date('effective_at')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['type', 'version']);
            $table->index(['type', 'status']);
        });

        // Who agreed to which version, when, and in which flow.
        Schema::create('legal_acceptances', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('document_id')->constrained('legal_documents')->cascadeOnDelete();
            $table->string('context', 32)->default('registration'); // registration | reacceptance
            $table->timestamp('accepted_at');
            $table->timestamps();

            $table->index(['user_id', 'document_id']);
            $table->index(['document_id', 'accepted_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('legal_acceptances');
        Schema::dropIfExists('legal_documents');
    }
};
