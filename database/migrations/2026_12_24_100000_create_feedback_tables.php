<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations. Private feedback from players, owners, staff and
     * organizers to CourtFlex. Only Admins read it; notes and assignments
     * never reach the person who wrote it.
     */
    public function up(): void
    {
        // The submitter's account may close later; their feedback stays.
        Schema::create('feedback', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('submitter_role', 16); // player | owner | staff | organizer
            $table->string('category', 24);
            $table->string('subject', 150);
            $table->text('message');
            $table->unsignedTinyInteger('rating')->nullable(); // 1 to 5
            $table->string('status', 16)->default('new'); // new | under_review | in_progress | resolved | closed
            $table->string('priority', 8)->default('normal'); // low | normal | high | urgent
            $table->string('app_version', 40)->nullable();
            $table->string('platform', 16)->nullable(); // web | pwa | android | ios
            $table->string('module_reference', 200)->nullable();
            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
            $table->index(['category', 'created_at']);
            $table->index(['user_id', 'created_at']);
            $table->index('archived_at');
        });

        // Screenshots, on the private disk. They are served only through a
        // permission check, never from a public address.
        Schema::create('feedback_attachments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('feedback_id')->constrained('feedback')->cascadeOnDelete();
            $table->string('path');
            $table->string('mime', 64);
            $table->unsignedInteger('size');
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->timestamps();
        });

        // Admin-only notes. Never shown to the submitter.
        Schema::create('feedback_notes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('feedback_id')->constrained('feedback')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('body');
            $table->timestamps();

            $table->index(['feedback_id', 'id']);
        });

        Schema::create('feedback_status_changes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('feedback_id')->constrained('feedback')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('from_status', 16)->nullable();
            $table->string('to_status', 16);
            $table->timestamps();

            $table->index(['feedback_id', 'id']);
        });
    }

    /**
     * Reverse the migrations. This deletes every piece of feedback, its notes
     * and its history. The screenshot files stay on disk until removed by hand.
     */
    public function down(): void
    {
        Schema::dropIfExists('feedback_status_changes');
        Schema::dropIfExists('feedback_notes');
        Schema::dropIfExists('feedback_attachments');
        Schema::dropIfExists('feedback');
    }
};
