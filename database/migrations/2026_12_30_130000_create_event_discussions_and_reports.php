<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations. The conversation inside one session or tournament,
     * what each person has read of it, and the event's final report.
     */
    public function up(): void
    {
        Schema::create('event_messages', function (Blueprint $table): void {
            $table->id();
            $table->string('event_type', 16);
            $table->unsignedBigInteger('event_id');
            // Empty for an update CourtFlex wrote, such as a new start time.
            $table->foreignId('user_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->string('kind', 16)->default('message'); // message | announcement | update
            $table->text('body');
            $table->string('status', 16)->default('visible'); // visible | hidden | deleted
            $table->string('hidden_reason', 300)->nullable();
            $table->foreignId('hidden_by')->nullable()->constrained('users')->nullOnDelete();
            // The same change is written once, however often it is saved.
            $table->string('dedupe_key', 120)->nullable()->unique();
            $table->timestamps();

            $table->index(['event_type', 'event_id', 'id']);
        });

        Schema::create('event_discussion_members', function (Blueprint $table): void {
            $table->id();
            $table->string('event_type', 16);
            $table->unsignedBigInteger('event_id');
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedBigInteger('last_read_id')->default(0);
            // A host can stop someone writing here without removing them from the event.
            $table->timestamp('muted_at')->nullable();
            $table->foreignId('muted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['event_type', 'event_id', 'user_id']);
        });

        Schema::create('event_reports', function (Blueprint $table): void {
            $table->id();
            $table->string('event_type', 16);
            $table->unsignedBigInteger('event_id');
            // Goes up when a corrected result changes the report.
            $table->unsignedInteger('version')->default(1);
            $table->json('data');
            // Which results it was built from, to notice a later correction.
            $table->string('results_stamp', 64);
            $table->timestamp('generated_at');
            $table->timestamp('corrected_at')->nullable();
            $table->timestamps();

            $table->unique(['event_type', 'event_id']);
        });

        Schema::table('app_notifications', function (Blueprint $table): void {
            // The event, match and court a notice is about.
            $table->json('about')->nullable();
        });
    }

    /**
     * Reverse the migrations. This removes every event message and report;
     * reports can be built again from the results.
     */
    public function down(): void
    {
        Schema::table('app_notifications', function (Blueprint $table): void {
            $table->dropColumn('about');
        });

        Schema::dropIfExists('event_reports');
        Schema::dropIfExists('event_discussion_members');
        Schema::dropIfExists('event_messages');
    }
};
