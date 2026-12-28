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
        // user_id is the person who wrote it; author_type and author_id are who
        // it speaks for, such as their venue or club.
        Schema::create('feed_posts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('author_type', 16)->default('user'); // user | venue | club | platform
            $table->unsignedBigInteger('author_id')->nullable();
            $table->string('category', 24)->default('community');
            $table->text('body');
            $table->string('visibility', 16)->default('members'); // public | members | club
            $table->string('status', 16)->default('published'); // published | hidden
            $table->foreignId('venue_id')->nullable()->constrained('tenants')->nullOnDelete();
            $table->foreignId('court_id')->nullable()->constrained('courts')->nullOnDelete();
            $table->string('event_type', 20)->nullable(); // open_play | tournament
            $table->unsignedBigInteger('event_id')->nullable();
            $table->unsignedInteger('reactions_count')->default(0);
            $table->unsignedInteger('comments_count')->default(0);
            $table->timestamp('published_at')->nullable();
            $table->timestamp('edited_at')->nullable();
            $table->string('hidden_reason', 300)->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['status', 'id']);
            $table->index(['category', 'status', 'id']);
            $table->index(['author_type', 'author_id']);
        });

        Schema::create('feed_post_images', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('feed_post_id')->constrained('feed_posts')->cascadeOnDelete();
            $table->string('path');
            $table->unsignedInteger('width');
            $table->unsignedInteger('height');
            $table->unsignedTinyInteger('position')->default(0);
            $table->timestamps();
        });

        // One reaction per person per post. A like is one type of reaction.
        Schema::create('feed_reactions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('feed_post_id')->constrained('feed_posts')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('type', 16)->default('like');
            $table->timestamps();

            $table->unique(['feed_post_id', 'user_id']);
        });

        Schema::create('feed_comments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('feed_post_id')->constrained('feed_posts')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('parent_id')->nullable()->constrained('feed_comments')->cascadeOnDelete();
            $table->text('body');
            $table->string('status', 16)->default('visible'); // visible | hidden | deleted
            $table->string('hidden_reason', 300)->nullable();
            $table->timestamp('edited_at')->nullable();
            $table->timestamps();

            $table->index(['feed_post_id', 'parent_id', 'id']);
        });

        Schema::create('feed_reports', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('subject_type', 16); // post | comment
            $table->unsignedBigInteger('subject_id');
            $table->string('reason', 24);
            $table->string('details', 500)->nullable();
            $table->string('status', 16)->default('open'); // open | dismissed | upheld | removed
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'subject_type', 'subject_id']);
            $table->index(['status', 'subject_type', 'subject_id']);
        });

        // Stops someone posting and commenting without closing their account.
        Schema::create('feed_restrictions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('reason', 300);
            $table->timestamp('ends_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('lifted_at')->nullable();
            $table->foreignId('lifted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['user_id', 'lifted_at']);
        });
    }

    /**
     * Reverse the migrations. This removes every post, comment and report.
     */
    public function down(): void
    {
        Schema::dropIfExists('feed_restrictions');
        Schema::dropIfExists('feed_reports');
        Schema::dropIfExists('feed_comments');
        Schema::dropIfExists('feed_reactions');
        Schema::dropIfExists('feed_post_images');
        Schema::dropIfExists('feed_posts');
    }
};
