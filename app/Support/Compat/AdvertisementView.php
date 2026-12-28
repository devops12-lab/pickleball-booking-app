<?php

namespace App\Support\Compat;

use App\Models\Advertisement;
use App\Models\Club;
use App\Services\FileUploadService;
use App\Support\FeedAccess;
use Carbon\CarbonImmutable;

/**
 * The advertisement contract in packages/api/src/advertisement-types.ts: the
 * player carousel reads the public shape, the Super Admin desk reads the full
 * one (status, scheduling, order).
 */
class AdvertisementView
{
    /**
     * The banner the player app renders: nothing it doesn't need.
     *
     * @return array<string, mixed>
     */
    public static function banner(Advertisement $advertisement): array
    {
        return [
            'id' => (string) $advertisement->id,
            'title' => (string) $advertisement->title,
            'tagline' => $advertisement->tagline,
            'advertiser' => $advertisement->advertiser,
            'image_url' => self::imageUrl($advertisement),
            'link_url' => $advertisement->link_url,
            'cta_label' => (string) ($advertisement->cta_label ?: 'Learn more'),
        ];
    }

    /**
     * Everything the Admin & Sysadmin desk lists and edits.
     *
     * @param  array<int, Club>|null  $clubs
     * @return array<string, mixed>
     */
    public static function advertisement(Advertisement $advertisement, ?array $clubs = null): array
    {
        $post = $advertisement->feedPost;
        $tags = [];

        if ($post !== null) {
            $post->loadMissing(['tags.user.playerProfile', 'tags.user.tenantUsers.role', 'tags.user.tenantUsers.tenant']);
            $activeTags = $post->tags->filter(fn ($tag): bool => $tag->user !== null && $tag->user->isActive());
            $clubs ??= FeedAccess::clubsByCreator($activeTags->pluck('user_id')->map(fn ($id): int => (int) $id)->unique()->values()->all());
            $tags = $activeTags
                ->map(fn ($tag): array => FeedAccess::taggedPerson($tag->user, $clubs))
                ->values()
                ->all();
        }

        return [
            ...self::banner($advertisement),
            'body' => $advertisement->body,
            'feed_post_id' => $advertisement->feed_post_id === null ? null : (string) $advertisement->feed_post_id,
            'tags' => $tags,
            'reactions_count' => (int) ($post?->reactions_count ?? 0),
            'comments_count' => (int) ($post?->comments_count ?? 0),
            'shares_count' => (int) ($post?->shares_count ?? 0),
            'is_active' => (bool) $advertisement->is_active,
            'sort_order' => (int) $advertisement->sort_order,
            'starts_at' => $advertisement->starts_at->toIso8601String(),
            'ends_at' => $advertisement->ends_at?->toIso8601String(),
            'created_at' => $advertisement->created_at->toIso8601String(),
            'status' => self::status($advertisement),
        ];
    }

    public static function status(Advertisement $advertisement, ?CarbonImmutable $now = null): string
    {
        $now ??= CarbonImmutable::now();

        if ($advertisement->ends_at !== null && $advertisement->ends_at->lessThanOrEqualTo($now)) {
            return 'ended';
        }

        if (! $advertisement->is_active) {
            return 'paused';
        }

        if ($advertisement->starts_at->greaterThan($now)) {
            return 'scheduled';
        }

        return 'live';
    }

    /** A stored upload resolves through the upload disk; a pasted URL is used as is. */
    public static function imageUrl(Advertisement $advertisement): ?string
    {
        $path = (string) $advertisement->image_path;

        if ($path === '') {
            return null;
        }

        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            return $path;
        }

        // Root-relative URLs (such as /storage/... or /admin/samples/ads/...) are already
        // servable from the app origin; never prefix them with /storage/ a second time.
        if (str_starts_with($path, '/') && ! str_starts_with($path, '//')) {
            return $path;
        }

        if (str_starts_with($path, 'storage/')) {
            return '/'.$path;
        }

        // The public disk is served from this app's own origin, so a root-relative
        // path keeps working behind any host (local proxy, tunnel or production).
        if ((string) config('filesystems.upload_disk', 'public') === 'public') {
            return '/storage/'.ltrim($path, '/');
        }

        return app(FileUploadService::class)->url($path);
    }
}
