<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations. CourtFlex administrators write the feed's posts, so a
     * post gains a title, a schedule, pinning, a button, tags and shares.
     */
    public function up(): void
    {
        // A post goes live at `published_at` and drops off after `expires_at`.
        // Status is draft | published | hidden | archived.
        Schema::table('feed_posts', function (Blueprint $table): void {
            $table->string('title', 120)->nullable()->after('category');
            $table->string('cta_label', 40)->nullable()->after('event_id');
            $table->string('cta_url', 500)->nullable()->after('cta_label');
            $table->boolean('is_sponsored')->default(false)->after('cta_url');
            $table->boolean('is_pinned')->default(false)->after('is_sponsored');
            $table->unsignedSmallInteger('priority')->default(0)->after('is_pinned');
            $table->timestamp('expires_at')->nullable()->after('published_at');
            $table->unsignedInteger('shares_count')->default(0)->after('comments_count');

            $table->index(['status', 'is_pinned', 'priority']);
        });

        // People mentioned in a post. `notified_at` is set once they are told,
        // so saving the post again never tells them twice.
        Schema::create('feed_post_tags', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('feed_post_id')->constrained('feed_posts')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamp('notified_at')->nullable();
            $table->timestamps();

            $table->unique(['feed_post_id', 'user_id']);
            $table->index(['user_id', 'feed_post_id']);
        });

        // One share per signed-in person per post, so the count can't be pumped.
        Schema::create('feed_shares', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('feed_post_id')->constrained('feed_posts')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('channel', 16);
            $table->timestamps();

            $table->unique(['feed_post_id', 'user_id']);
        });
    }

    /**
     * Reverse the migrations. This removes every tag and share, and each
     * post's title, schedule, pin and button.
     */
    public function down(): void
    {
        Schema::dropIfExists('feed_shares');
        Schema::dropIfExists('feed_post_tags');

        Schema::table('feed_posts', function (Blueprint $table): void {
            $table->dropIndex(['status', 'is_pinned', 'priority']);
            $table->dropColumn([
                'title', 'cta_label', 'cta_url', 'is_sponsored', 'is_pinned', 'priority', 'expires_at', 'shares_count',
            ]);
        });
    }
};
