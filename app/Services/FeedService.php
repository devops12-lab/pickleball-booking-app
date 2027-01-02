<?php

namespace App\Services;

use App\Models\FeedComment;
use App\Models\FeedPost;
use App\Models\FeedPostTag;
use App\Models\FeedReaction;
use App\Models\FeedReport;
use App\Models\FeedShare;
use App\Models\User;
use App\Support\Compat\FeedView;
use App\Support\Compat\NotificationService;
use App\Support\FeedAccess;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Every change to the community feed. Counters only move when a row really
 * changed, so repeated and simultaneous requests can't make them drift.
 */
class FeedService
{
    public function __construct(private FeedImageStore $images) {}

    /**
     * Save a new post with its photos and tags. A post with no status is
     * published now.
     *
     * @param  array<string, mixed>  $attributes
     * @param  list<UploadedFile>  $photos
     * @param  list<int>  $tagIds
     */
    public function publish(User $user, array $attributes, array $photos, array $tagIds = []): FeedPost
    {
        $stored = [];

        try {
            foreach ($photos as $photo) {
                $stored[] = $this->images->store($photo);
            }

            return DB::transaction(function () use ($user, $attributes, $stored, $tagIds): FeedPost {
                $post = FeedPost::query()->create([
                    'status' => 'published',
                    'published_at' => now(),
                    ...$attributes,
                    'user_id' => $user->id,
                ]);

                foreach ($stored as $position => $image) {
                    $post->images()->create([
                        'path' => $image['path'],
                        'width' => $image['width'],
                        'height' => $image['height'],
                        'position' => $position,
                    ]);
                }

                $this->syncTags($post, $tagIds);

                return $post;
            });
        } catch (Throwable $exception) {
            foreach ($stored as $image) {
                $this->images->delete($image['path']);
            }

            throw $exception;
        }
    }

    /**
     * Save an edited post. Tags are replaced only when `$tagIds` is given;
     * people already told keep that, so saving again never tells them twice.
     *
     * @param  array<string, mixed>  $values
     * @param  list<int>|null  $tagIds
     */
    public function savePost(FeedPost $post, array $values, ?array $tagIds): void
    {
        DB::transaction(function () use ($post, $values, $tagIds): void {
            if ($values !== []) {
                $post->update($values);
            }

            if ($tagIds !== null) {
                $this->syncTags($post, $tagIds);
            }
        });
    }

    /**
     * Tell tagged people about a live post, once each. A draft or scheduled
     * post waits: `feed:notify-tags` tells them when it goes live.
     */
    public function notifyTags(FeedPost $post): int
    {
        if (! $post->isLive()) {
            return 0;
        }

        $tags = FeedPostTag::query()
            ->with('user')
            ->where('feed_post_id', $post->id)
            ->whereNull('notified_at')
            ->get();
        $told = 0;
        $what = $post->title !== null && $post->title !== '' ? "\"{$post->title}\"" : 'an announcement';

        foreach ($tags as $tag) {
            // Claim the tag first, so two saves at once can't both send it.
            $claimed = FeedPostTag::query()->whereKey($tag->id)->whereNull('notified_at')->update(['notified_at' => now()]);

            if ($claimed !== 1 || $tag->user === null || ! $tag->user->isActive()) {
                continue;
            }

            NotificationService::notifyOnce(
                "feed.tag:{$post->id}:{$tag->user_id}",
                (int) $tag->user_id,
                'platform',
                'feed.tagged',
                'You were mentioned in a CourtFlex post',
                FeedView::OFFICIAL_NAME." tagged you in {$what}.",
                $post->publicPath(),
            );
            $told++;
        }

        return $told;
    }

    /**
     * @param  list<int>  $tagIds
     */
    private function syncTags(FeedPost $post, array $tagIds): void
    {
        FeedPostTag::query()
            ->where('feed_post_id', $post->id)
            ->when($tagIds !== [], fn ($q) => $q->whereNotIn('user_id', $tagIds))
            ->delete();

        $now = now();
        FeedPostTag::query()->insertOrIgnore(array_map(fn (int $userId): array => [
            'feed_post_id' => $post->id,
            'user_id' => $userId,
            'created_at' => $now,
            'updated_at' => $now,
        ], $tagIds));
    }

    /** The first share from an account counts; later ones don't. */
    public function share(FeedPost $post, User $user, string $channel): void
    {
        DB::transaction(function () use ($post, $user, $channel): void {
            $added = FeedShare::query()->insertOrIgnore([
                'feed_post_id' => $post->id,
                'user_id' => $user->id,
                'channel' => $channel,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            if ($added === 1) {
                FeedPost::query()->whereKey($post->id)->toBase()->increment('shares_count');
            }
        });
    }

    public function deletePost(FeedPost $post): void
    {
        $paths = $post->images()->pluck('path');

        DB::transaction(function () use ($post): void {
            $post->images()->delete();
            $post->delete();
            $this->closeReports('post', (int) $post->id, 'removed');
        });

        $paths->each(fn (string $path) => $this->images->delete($path));
    }

    public function react(FeedPost $post, User $user, string $type = 'like'): void
    {
        DB::transaction(function () use ($post, $user, $type): void {
            $added = FeedReaction::query()->insertOrIgnore([
                'feed_post_id' => $post->id,
                'user_id' => $user->id,
                'type' => $type,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            if ($added === 1) {
                FeedPost::query()->whereKey($post->id)->toBase()->increment('reactions_count');

                return;
            }

            // Already reacted: switching from like to love keeps the count.
            FeedReaction::query()
                ->where('feed_post_id', $post->id)
                ->where('user_id', $user->id)
                ->where('type', '!=', $type)
                ->update(['type' => $type, 'updated_at' => now()]);
        });
    }

    public function unreact(FeedPost $post, User $user): void
    {
        DB::transaction(function () use ($post, $user): void {
            $removed = FeedReaction::query()
                ->where('feed_post_id', $post->id)
                ->where('user_id', $user->id)
                ->delete();

            if ($removed === 1) {
                FeedPost::query()->whereKey($post->id)->where('reactions_count', '>', 0)->toBase()->decrement('reactions_count');
            }
        });
    }

    public function comment(FeedPost $post, User $user, string $body, ?FeedComment $replyTo): FeedComment
    {
        $comment = DB::transaction(function () use ($post, $user, $body, $replyTo): FeedComment {
            $comment = FeedComment::query()->create([
                'feed_post_id' => $post->id,
                'user_id' => $user->id,
                // Replying to a reply joins the same thread.
                'parent_id' => $replyTo?->parent_id ?? $replyTo?->id,
                'body' => $body,
                'status' => 'visible',
            ]);

            FeedPost::query()->whereKey($post->id)->toBase()->increment('comments_count');

            return $comment;
        });

        $this->tellPeople($post, $comment, $user, $replyTo);

        return $comment;
    }

    /** Take a comment out of view, or put it back. False when it already was. */
    public function setCommentStatus(FeedComment $comment, string $from, string $to, ?string $reason = null): bool
    {
        return DB::transaction(function () use ($comment, $from, $to, $reason): bool {
            $values = ['status' => $to, 'hidden_reason' => $to === 'hidden' ? $reason : null, 'updated_at' => now()];

            if ($to === 'deleted') {
                $values['body'] = '';
            }

            $changed = FeedComment::query()->whereKey($comment->id)->where('status', $from)->toBase()->update($values);

            if ($changed !== 1) {
                return false;
            }

            $post = FeedPost::withTrashed()->whereKey($comment->feed_post_id);

            if ($to === 'visible') {
                $post->toBase()->increment('comments_count');
            } elseif ($from === 'visible') {
                $post->where('comments_count', '>', 0)->toBase()->decrement('comments_count');
            }

            if ($to === 'deleted') {
                $this->closeReports('comment', (int) $comment->id, 'removed');
            }

            return true;
        });
    }

    public function closeReports(string $subjectType, int $subjectId, string $status, ?int $byUserId = null): int
    {
        return FeedReport::query()
            ->where('subject_type', $subjectType)
            ->where('subject_id', $subjectId)
            ->where('status', 'open')
            ->update(['status' => $status, 'resolved_by' => $byUserId, 'resolved_at' => now()]);
    }

    private function tellPeople(FeedPost $post, FeedComment $comment, User $by, ?FeedComment $replyTo): void
    {
        $link = $post->publicPath();
        $preview = Str::limit($comment->body, 100);
        $repliedTo = $replyTo === null ? null : (int) $replyTo->user_id;
        // Administrators answer as CourtFlex, never under their own name.
        $byName = FeedAccess::isPlatformStaff($by) ? FeedView::OFFICIAL_NAME : $by->name;

        if ($repliedTo !== null && $repliedTo !== (int) $by->id) {
            NotificationService::notify($repliedTo, 'friends', 'feed.reply', "{$byName} replied to your comment", $preview, $link);
        }

        if ((int) $post->user_id !== (int) $by->id && (int) $post->user_id !== $repliedTo) {
            NotificationService::notify((int) $post->user_id, 'friends', 'feed.comment', "{$byName} commented on your post", $preview, $link);
        }
    }
}
