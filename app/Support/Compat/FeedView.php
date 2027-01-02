<?php

namespace App\Support\Compat;

use App\Models\Club;
use App\Models\FeedComment;
use App\Models\FeedPost;
use App\Models\FeedPostImage;
use App\Models\FeedReaction;
use App\Models\OpenPlaySession;
use App\Models\Tournament;
use App\Models\User;
use App\Services\FileUploadService;
use App\Support\FeedAccess;
use App\Support\PublicPlayer;
use Illuminate\Support\Collection;

/**
 * The community feed contract in packages/api/src/feed.ts.
 */
class FeedView
{
    /** The name CourtFlex posts, comments and replies under. */
    public const OFFICIAL_NAME = 'CourtFlex Official';

    /** @var list<string> */
    public const WITH = [
        'advertisement',
        'user.playerProfile', 'images', 'venue', 'court', 'authorVenue', 'authorClub',
        'tags.user.playerProfile', 'tags.user.tenantUsers.role', 'tags.user.tenantUsers.tenant',
    ];

    /**
     * @param  Collection<int, FeedPost>  $posts
     * @return list<array<string, mixed>>
     */
    public static function posts(Collection $posts, ?User $viewer): array
    {
        $liked = $viewer === null ? collect() : FeedReaction::query()
            ->where('user_id', $viewer->id)
            ->whereIn('feed_post_id', $posts->pluck('id'))
            ->pluck('type', 'feed_post_id');
        $manageable = FeedAccess::manageable($posts, $viewer);
        $events = self::events($posts);
        $reactionCounts = self::reactionCounts($posts);
        $clubs = FeedAccess::clubsByCreator($posts->flatMap(fn (FeedPost $post) => $post->tags->pluck('user_id'))->unique()->values()->all());

        return $posts->map(function (FeedPost $post) use ($liked, $manageable, $events, $reactionCounts, $clubs): array {
            $isAd = $post->advertisement !== null;
            $canManage = $isAd ? false : $manageable[(int) $post->id];
            $images = $post->images->map(fn (FeedPostImage $image): array => [
                'url' => self::imageUrl((string) $image->path),
                'width' => $image->width,
                'height' => $image->height,
            ])->all();

            if ($images === [] && $post->advertisement !== null) {
                $adImageUrl = AdvertisementView::imageUrl($post->advertisement);

                if ($adImageUrl !== null) {
                    $images = [['url' => $adImageUrl, 'width' => 1280, 'height' => 720]];
                }
            }

            return [
                'id' => (string) $post->id,
                'public_path' => $post->publicPath(),
                'author' => $isAd ? ['type' => 'platform', 'slug' => null, ...self::official()] : self::author($post),
                'category' => $isAd ? 'advertisement' : (string) $post->category,
                'title' => $post->title,
                'body' => (string) $post->body,
                'advertiser' => $post->advertisement?->advertiser,
                'images' => $images,
                'visibility' => (string) $post->visibility,
                'status' => (string) $post->status,
                // Scheduled and expired are worked out from the dates.
                'display_status' => $post->displayStatus(),
                'hidden_reason' => $canManage ? $post->hidden_reason : null,
                'venue' => $post->venue === null || ! $post->venue->isActive() ? null : [
                    'slug' => (string) $post->venue->slug,
                    'name' => (string) $post->venue->name,
                ],
                'court' => $post->court === null ? null : [
                    'id' => (string) $post->court->id,
                    'public_path' => $post->court->publicPath(),
                    'name' => (string) $post->court->name,
                ],
                'event' => $events[$post->event_type.':'.$post->event_id] ?? null,
                'published_at' => ($post->published_at ?? $post->created_at)->toIso8601String(),
                'expires_at' => $post->expires_at?->toIso8601String(),
                'edited_at' => $post->edited_at?->toIso8601String(),
                'cta' => $post->cta_url === null ? null : [
                    'label' => (string) ($post->cta_label ?: 'Learn more'),
                    'url' => (string) $post->cta_url,
                ],
                'is_sponsored' => $isAd ? true : (bool) $post->is_sponsored,
                'is_pinned' => (bool) $post->is_pinned,
                'priority' => (int) $post->priority,
                'tags' => self::tags($post, $clubs),
                'reactions_count' => $post->reactions_count ?? 0,
                'reaction_counts' => $reactionCounts[(int) $post->id],
                'comments_count' => $post->comments_count ?? 0,
                'shares_count' => (int) ($post->shares_count ?? 0),
                'my_reaction' => $liked->get($post->id),
                'can_manage' => $canManage,
            ];
        })->values()->all();
    }

    /**
     * How many of each reaction every post has, in one query.
     *
     * @param  Collection<int, FeedPost>  $posts
     * @return array<int, array<string, int>>
     */
    public static function reactionCounts(Collection $posts): array
    {
        $empty = array_fill_keys(FeedPost::REACTIONS, 0);
        $counts = $posts->isEmpty() ? collect() : FeedReaction::query()
            ->whereIn('feed_post_id', $posts->pluck('id'))
            ->toBase()
            ->select('feed_post_id', 'type')
            ->selectRaw('count(*) as total')
            ->groupBy('feed_post_id', 'type')
            ->get()
            ->groupBy('feed_post_id');

        return $posts->mapWithKeys(fn (FeedPost $post): array => [
            (int) $post->id => array_merge($empty, $counts->get($post->id, collect())
                ->filter(fn (object $row): bool => array_key_exists((string) $row->type, $empty))
                ->mapWithKeys(fn (object $row): array => [(string) $row->type => (int) $row->total])
                ->all()),
        ])->all();
    }

    /**
     * Tagged people who still have an active account.
     *
     * @param  array<int, Club>  $clubs
     * @return list<array<string, mixed>>
     */
    private static function tags(FeedPost $post, array $clubs): array
    {
        return $post->tags
            ->filter(fn ($tag): bool => $tag->user !== null && $tag->user->isActive())
            ->map(fn ($tag): array => FeedAccess::taggedPerson($tag->user, $clubs))
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    public static function post(FeedPost $post, ?User $viewer): array
    {
        return self::posts(collect([$post->loadMissing(self::WITH)]), $viewer)[0];
    }

    /**
     * A comment with its replies. Removed comments keep their place without
     * their words while people's replies are still under them.
     *
     * @return array<string, mixed>
     */
    public static function comment(FeedComment $comment, ?User $viewer): array
    {
        $isVisible = $comment->status === 'visible';
        $isMine = $viewer !== null && (int) $comment->user_id === (int) $viewer->id;

        return [
            'id' => (string) $comment->id,
            'parent_id' => $comment->parent_id === null ? null : (string) $comment->parent_id,
            'author' => $isVisible ? self::commenter($comment->user) : null,
            'body' => $isVisible ? (string) $comment->body : '',
            'status' => (string) $comment->status,
            'created_at' => $comment->created_at->toIso8601String(),
            'edited_at' => $comment->edited_at?->toIso8601String(),
            'is_mine' => $isMine && $isVisible,
            'replies' => $comment->relationLoaded('replies')
                ? $comment->replies->map(fn (FeedComment $reply): array => self::comment($reply, $viewer))->all()
                : [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function event(Tournament|OpenPlaySession $event): array
    {
        $isTournament = $event instanceof Tournament;

        return [
            'type' => $isTournament ? 'tournament' : 'open_play',
            'id' => (string) $event->id,
            'public_path' => $isTournament ? null : $event->publicPath(),
            'slug' => $isTournament ? (string) $event->slug : (string) $event->id,
            'title' => (string) ($isTournament ? $event->name : $event->title),
            'starts_at' => $event->starts_at?->toIso8601String(),
            'has_ended' => $isTournament
                ? CompetitionView::status($event->status) === 'completed'
                : Contract::openPlayStatus($event) === 'completed',
        ];
    }

    /**
     * Who the post speaks for. The person behind a venue, club or CourtFlex post isn't named.
     *
     * @return array<string, mixed>
     */
    public static function author(FeedPost $post): array
    {
        [$name, $slug, $logo] = match ($post->author_type) {
            'venue' => [$post->authorVenue?->name, $post->authorVenue?->slug, $post->authorVenue?->logo],
            'club' => [$post->authorClub?->name, $post->authorClub?->slug, $post->authorClub?->logo],
            'platform' => [self::OFFICIAL_NAME, null, null],
            default => [null, null, null],
        };

        if ($post->author_type === 'platform') {
            return ['type' => 'platform', 'slug' => null, ...self::official()];
        }

        if ($post->author_type !== 'user') {
            return [
                ...self::emptyPerson(),
                'type' => (string) $post->author_type,
                'id' => (string) $post->author_id,
                'slug' => $slug,
                'name' => (string) $name,
                'avatar_url' => Contract::avatarUrl($logo),
            ];
        }

        return ['type' => 'user', 'slug' => null, ...self::commenter($post->user)];
    }

    /**
     * @return array<string, mixed>
     */
    private static function commenter(?User $user): array
    {
        if ($user === null || ! $user->isActive()) {
            return [...self::emptyPerson(), 'name' => 'Former member'];
        }

        // Administrators answer as CourtFlex Official: their own name and photo stay private.
        if (in_array((int) $user->id, self::staffIds(), true)) {
            return self::official();
        }

        return [...PublicPlayer::card($user), 'is_official' => false];
    }

    /**
     * How CourtFlex appears on the feed: its own name and app icon, never the
     * Admin or System Admin behind a post, comment or reply.
     *
     * @return array{id: string, name: string, avatar_url: string, avatar_style: null, avatar_frame: null, profile_open: false, is_official: true}
     */
    public static function official(): array
    {
        return [
            ...self::emptyPerson(),
            'name' => self::OFFICIAL_NAME,
            'avatar_url' => rtrim((string) config('app.frontend_url'), '/').'/icons/icon-192.png',
            'is_official' => true,
        ];
    }

    /**
     * Admins and System Admins, looked up once per request.
     *
     * @return list<int>
     */
    private static function staffIds(): array
    {
        return once(fn (): array => User::query()
            ->whereHas('tenantUsers', fn ($query) => $query
                ->where('status', 'active')
                ->whereHas('role', fn ($role) => $role->whereIn('name', ['admin', 'sysadmin'])))
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all());
    }

    /**
     * @return array<string, mixed>
     */
    private static function emptyPerson(): array
    {
        return ['id' => '', 'name' => '', 'avatar_url' => null, 'avatar_style' => null, 'avatar_frame' => null, 'profile_open' => false];
    }

    /**
     * The events these posts link to, minus any that are no longer open.
     *
     * @param  Collection<int, FeedPost>  $posts
     * @return array<string, array<string, mixed>>
     */
    private static function events(Collection $posts): array
    {
        $ids = fn (string $type): Collection => $posts->where('event_type', $type)->pluck('event_id')->filter()->unique();
        $sessionIds = $ids('open_play');
        $tournamentIds = $ids('tournament');

        return collect()
            ->concat($sessionIds->isEmpty() ? [] : OpenPlaySession::query()->whereIn('id', $sessionIds)->get())
            ->concat($tournamentIds->isEmpty() ? [] : Tournament::query()->whereIn('id', $tournamentIds)->get())
            ->filter(fn (Tournament|OpenPlaySession $event): bool => FeedAccess::isOpenEvent($event))
            ->mapWithKeys(function (Tournament|OpenPlaySession $event): array {
                $view = self::event($event);

                return [$view['type'].':'.$view['id'] => $view];
            })
            ->all();
    }

    public static function imageUrl(string $path): string
    {
        if ((string) config('filesystems.upload_disk', 'public') === 'public') {
            return '/storage/'.ltrim($path, '/');
        }

        return app(FileUploadService::class)->url($path);
    }
}
