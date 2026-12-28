<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('advertisements', function (Blueprint $table): void {
            $table->text('body')->nullable()->after('tagline');
            $table->foreignId('feed_post_id')
                ->nullable()
                ->unique()
                ->after('created_by')
                ->constrained('feed_posts')
                ->nullOnDelete();
        });

        // Backfill a linked CourtFlex Official FeedPost for every existing advertisement
        // so old ads immediately support reactions, comments, shares, and sponsor tagging.
        $fallbackUserId = DB::table('users')->orderBy('id')->value('id');

        if ($fallbackUserId === null) {
            return;
        }

        $ads = DB::table('advertisements')->whereNull('feed_post_id')->orderBy('id')->get();
        $now = now();

        foreach ($ads as $ad) {
            $ownerId = $ad->created_by && DB::table('users')->where('id', $ad->created_by)->exists()
                ? $ad->created_by
                : $fallbackUserId;

            $postId = DB::table('feed_posts')->insertGetId([
                'user_id' => $ownerId,
                'author_type' => 'platform',
                'author_id' => 0,
                'category' => 'advertisement',
                'title' => $ad->title,
                'body' => $ad->body ?: ($ad->tagline ?: $ad->title),
                'visibility' => 'public',
                'status' => $ad->is_active ? 'published' : 'archived',
                'cta_label' => $ad->link_url ? ($ad->cta_label ?: 'Learn more') : null,
                'cta_url' => $ad->link_url,
                'is_sponsored' => true,
                'is_pinned' => false,
                'priority' => 0,
                'published_at' => $ad->starts_at ?? $ad->created_at ?? $now,
                'expires_at' => $ad->ends_at,
                'created_at' => $ad->created_at ?? $now,
                'updated_at' => $ad->updated_at ?? $now,
            ]);

            DB::table('advertisements')
                ->where('id', $ad->id)
                ->update(['feed_post_id' => $postId]);
        }
    }

    public function down(): void
    {
        Schema::table('advertisements', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('feed_post_id');
            $table->dropColumn('body');
        });
    }
};
