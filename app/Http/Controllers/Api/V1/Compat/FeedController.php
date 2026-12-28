<?php

namespace App\Http\Controllers\Api\V1\Compat;

use App\Http\Controllers\Controller;
use App\Http\Traits\ApiResponse;
use App\Models\Advertisement;
use App\Models\Court;
use App\Models\FeedComment;
use App\Models\FeedPost;
use App\Models\FeedReport;
use App\Models\FeedShare;
use App\Models\OpenPlaySession;
use App\Models\Tournament;
use App\Models\User;
use App\Services\FeedService;
use App\Support\Compat\AdminView;
use App\Support\Compat\FeedView;
use App\Support\FeedAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * The community feed: reading, posting, reacting, commenting, sharing and
 * reporting. Only CourtFlex administrators post; see FeedAccess.
 */
class FeedController extends Controller
{
    use ApiResponse;

    private const PAGE_SIZE = 10;

    private const COMMENT_PAGE_SIZE = 20;

    private const MAX_REPLIES = 100;

    /** The Feed tab shows "99+" past this. */
    private const MAX_UNREAD = 99;

    /** Someone who has never opened the feed counts the posts from this many days. */
    private const FIRST_VISIT_DAYS = 7;

    /** Pinned posts shown above the first page. */
    private const MAX_PINNED = 5;

    /** @var list<string> */
    private const REPORT_REASONS = ['spam', 'abuse', 'inappropriate', 'misleading', 'other'];

    public function __construct(private FeedService $feed) {}

    public function index(Request $request): JsonResponse
    {
        $input = $request->validate([
            'category' => ['nullable', Rule::in(FeedPost::CATEGORIES)],
            'mine' => ['nullable', 'boolean'],
            'before' => ['nullable', 'integer', 'min:1'],
        ]);
        $viewer = $this->viewer($request);
        $query = FeedPost::query()->with(FeedView::WITH);

        if (($input['mine'] ?? false) && $viewer !== null) {
            // Their own list also shows what a moderator hid, and why.
            $this->whereMine($query, $viewer);
        } else {
            FeedAccess::visibleTo($query, $viewer);
        }

        $query->when($input['category'] ?? null, fn (Builder $q, string $category): Builder => $q->where('category', $category));

        // Pinned posts lead the first page, most important first, and stay out
        // of the pages after it so nothing repeats.
        $pinned = isset($input['before']) ? collect() : (clone $query)
            ->where('is_pinned', true)
            ->orderByDesc('priority')
            ->orderByDesc('feed_posts.id')
            ->limit(self::MAX_PINNED)
            ->get();

        $posts = $query
            ->where('is_pinned', false)
            ->when($input['before'] ?? null, fn (Builder $q, mixed $before): Builder => $q->where('feed_posts.id', '<', (int) $before))
            ->orderByDesc('feed_posts.id')
            ->limit(self::PAGE_SIZE + 1)
            ->get();
        $page = $posts->take(self::PAGE_SIZE);

        return $this->successResponse(
            data: FeedView::posts($pinned->concat($page), $viewer),
            meta: ['next_cursor' => $posts->count() > self::PAGE_SIZE ? (string) $page->last()->id : null],
        );
    }

    public function show(Request $request, string $post): JsonResponse
    {
        $viewer = $this->viewer($request);
        $row = $this->findReadable($post, $viewer);

        return $row === null ? $this->notFound() : $this->successResponse(data: FeedView::post($row, $viewer));
    }

    /**
     * Posts and ads this person can read that went live since they last opened
     * the feed, including the sponsored ads shown between posts. Their own posts don't count.
     */
    public function unreadCount(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $since = $user->feed_seen_at ?? now()->subDays(self::FIRST_VISIT_DAYS);

        $count = FeedAccess::visibleTo(FeedPost::query(), $user)
            ->where('feed_posts.user_id', '!=', $user->id)
            ->where(fn (Builder $q): Builder => $q
                ->where('feed_posts.published_at', '>', $since)
                ->orWhere(fn (Builder $now): Builder => $now
                    ->whereNull('feed_posts.published_at')
                    ->where('feed_posts.created_at', '>', $since)))
            ->count();
        $count += Advertisement::query()->showing()->where('starts_at', '>', $since)->count();

        return $this->successResponse(data: ['count' => min($count, self::MAX_UNREAD + 1), 'max' => self::MAX_UNREAD]);
    }

    /** The person opened the feed: what's there now is no longer new. */
    public function markSeen(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $user->forceFill(['feed_seen_at' => now()])->saveQuietly();

        return $this->successResponse(data: ['count' => 0, 'max' => self::MAX_UNREAD]);
    }

    /** Who the signed-in person may post as, and the events and courts they can link. */
    public function options(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $restriction = FeedAccess::restrictionOn($user);

        $identities = array_map(function (array $identity) use ($user): array {
            $id = (int) $identity['id'];

            return [
                ...$identity,
                'events' => FeedAccess::eventsFor($user, $identity['type'], $id)
                    ->map(fn (Tournament|OpenPlaySession $event): array => FeedView::event($event))
                    ->all(),
                'courts' => $identity['type'] !== 'venue' ? [] : Court::query()
                    ->where('tenant_id', $id)
                    ->orderBy('name')
                    ->get(['id', 'name'])
                    ->map(fn (Court $court): array => ['id' => (string) $court->id, 'name' => (string) $court->name])
                    ->all(),
            ];
        }, FeedAccess::identities($user));

        return $this->successResponse(data: [
            'identities' => $identities,
            // Writing posts is for administrators. Everyone else reacts and comments.
            'can_write' => $identities !== [] && $restriction === null && $user->email_verified_at !== null,
            'blocked_reason' => $this->blockedReason($user),
        ]);
    }

    /** People an administrator can tag: players, venue owners and organizers. */
    public function people(Request $request): JsonResponse
    {
        if (! FeedAccess::isPlatformStaff($request->user())) {
            return $this->onlyAdmins();
        }

        $input = $request->validate(['q' => ['required', 'string', 'min:2', 'max:60']], [
            'q.required' => 'Type at least 2 letters of their name.',
            'q.min' => 'Type at least 2 letters of their name.',
        ]);

        return $this->successResponse(data: FeedAccess::searchTaggable($input['q']));
    }

    public function store(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if (! FeedAccess::isPlatformStaff($user)) {
            return $this->onlyAdmins();
        }

        if ($reason = $this->blockedReason($user)) {
            return $this->errorResponse($reason, code: Response::HTTP_FORBIDDEN);
        }

        $input = $request->validate([
            ...$this->postRules(),
            // Kept for older admin screens; every post speaks for CourtFlex.
            'author_type' => ['nullable', Rule::in(['platform'])],
            'author_id' => ['nullable', 'integer', 'in:0'],
            'category' => ['required', Rule::in(FeedPost::CATEGORIES)],
            'body' => ['required', 'string', 'max:2000'],
            'visibility' => ['required', Rule::in(['public', 'members'])],
            'status' => ['nullable', Rule::in(['draft', 'published'])],
            'images' => ['nullable', 'array', 'max:4'],
            'images.*' => ['image', 'mimes:jpg,jpeg,png,webp', 'max:5120', 'dimensions:max_width=4096,max_height=4096'],
        ], $this->postMessages());

        $event = $this->linkedEvent($user, 'platform', 0, $input);
        $court = $this->linkedCourt($input);
        $body = $this->cleanText($input['body']);
        $this->refuseSpam($user, $body, FeedPost::query()->where('user_id', $user->id), isTrusted: true);
        $tagIds = $this->taggedIds($input);
        $status = $input['status'] ?? 'published';
        $publishAt = isset($input['publish_at']) ? Carbon::parse($input['publish_at']) : null;

        if (isset($input['expires_at']) && Carbon::parse($input['expires_at'])->lessThanOrEqualTo($publishAt ?? now())) {
            throw ValidationException::withMessages(['expires_at' => 'End the post after it goes live.']);
        }

        $post = $this->feed->publish($user, [
            'author_type' => 'platform',
            'author_id' => 0,
            'category' => $input['category'],
            'title' => $this->cleanTitle($input['title'] ?? null),
            'body' => $body,
            'visibility' => $input['visibility'],
            'status' => $status,
            'published_at' => $status === 'published' ? ($publishAt ?? now()) : $publishAt,
            'expires_at' => $input['expires_at'] ?? null,
            'venue_id' => $court?->tenant_id ?? $event?->tenant_id,
            'court_id' => $court?->id,
            'event_type' => $event === null ? null : $input['event_type'],
            'event_id' => $event?->id,
            'cta_label' => $this->ctaLabel($input),
            'cta_url' => $input['cta_url'] ?? null,
            'is_sponsored' => (bool) ($input['is_sponsored'] ?? false),
            'is_pinned' => (bool) ($input['is_pinned'] ?? false),
            'priority' => (int) ($input['priority'] ?? 0),
        ], array_values($request->file('images', [])), $tagIds ?? []);

        $this->feed->notifyTags($post);
        $this->audit('feed.post_created', 'Wrote a feed post', $post);

        return $this->successResponse(
            data: FeedView::post($post->refresh(), $user),
            message: $post->isLive() ? 'Posted.' : ($status === 'draft' ? 'Draft saved.' : 'Post scheduled.'),
            code: Response::HTTP_CREATED,
        );
    }

    public function update(Request $request, string $post): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if (! FeedAccess::isPlatformStaff($user)) {
            return $this->onlyAdmins();
        }

        $row = $this->findReadable($post, $user);

        if ($row === null) {
            return $this->notFound();
        }

        if ($reason = $this->blockedReason($user)) {
            return $this->errorResponse($reason, code: Response::HTTP_FORBIDDEN);
        }

        if ($row->status === 'hidden') {
            return $this->errorResponse('A moderator hid this post. Restore it before editing.', code: Response::HTTP_CONFLICT);
        }

        $input = $request->validate([
            ...$this->postRules(),
            'category' => ['sometimes', Rule::in(FeedPost::CATEGORIES)],
            'body' => ['sometimes', 'required', 'string', 'max:2000'],
            'visibility' => ['sometimes', Rule::in(['public', 'members'])],
            'status' => ['sometimes', Rule::in(['draft', 'published', 'archived'])],
        ], $this->postMessages());

        $values = [];

        if (array_key_exists('body', $input)) {
            $values['body'] = $this->cleanText($input['body']);
            $this->refuseLinks($values['body'], isTrusted: true);
        }

        foreach (['category', 'visibility', 'expires_at', 'cta_url'] as $field) {
            if (array_key_exists($field, $input)) {
                $values[$field] = $input[$field];
            }
        }

        foreach (['is_sponsored', 'is_pinned'] as $flag) {
            if (array_key_exists($flag, $input)) {
                $values[$flag] = (bool) $input[$flag];
            }
        }

        if (array_key_exists('priority', $input)) {
            $values['priority'] = (int) ($input['priority'] ?? 0);
        }

        if (array_key_exists('title', $input)) {
            $values['title'] = $this->cleanTitle($input['title']);
        }

        if (array_key_exists('cta_label', $input) || array_key_exists('cta_url', $input)) {
            $values['cta_label'] = $this->ctaLabel([...$row->only(['cta_url', 'cta_label']), ...$input]);
        }

        if (array_key_exists('event_id', $input)) {
            $event = $this->linkedEvent($user, 'platform', 0, $input);
            $values['event_type'] = $event === null ? null : $input['event_type'];
            $values['event_id'] = $event?->id;
        }

        $status = $input['status'] ?? $row->status;
        $publishAt = array_key_exists('publish_at', $input)
            ? ($input['publish_at'] === null ? null : Carbon::parse($input['publish_at']))
            : $row->published_at;

        if ($status !== $row->status || array_key_exists('publish_at', $input)) {
            $values['status'] = $status;
            // Publishing without a time means now. A draft keeps its planned time.
            $values['published_at'] = $status === 'published' && $publishAt === null ? now() : $publishAt;
        }

        $expiresAt = $values['expires_at'] ?? $row->expires_at;
        $goesLiveAt = $values['published_at'] ?? $row->published_at ?? now();

        if ($expiresAt !== null && Carbon::parse($expiresAt)->lessThanOrEqualTo(Carbon::parse($goesLiveAt))) {
            throw ValidationException::withMessages(['expires_at' => 'End the post after it goes live.']);
        }

        if (isset($values['body']) && $values['body'] !== $row->body) {
            $values['edited_at'] = now();
        }

        $this->feed->savePost($row, $values, $this->taggedIds($input));
        $this->feed->notifyTags($row->refresh());
        $this->audit('feed.post_updated', 'Edited a feed post', $row);

        return $this->successResponse(data: FeedView::post($row->refresh(), $user), message: 'Post saved.');
    }

    public function destroy(Request $request, string $post): JsonResponse
    {
        if (! FeedAccess::isPlatformStaff($request->user())) {
            return $this->onlyAdmins();
        }

        $row = $this->findReadable($post, $request->user());

        if ($row === null) {
            return $this->notFound();
        }

        $this->audit('feed.post_deleted', 'Deleted a feed post', $row);
        $this->feed->deletePost($row);

        return $this->successResponse(data: ['id' => (string) $row->id], message: 'Post deleted.');
    }

    public function react(Request $request, string $post): JsonResponse
    {
        $input = $request->validate(['type' => ['nullable', Rule::in(FeedPost::REACTIONS)]], [
            'type.in' => 'Choose like, love, celebrate or support.',
        ]);

        return $this->changeReaction(
            $request,
            $post,
            fn (FeedPost $row, User $user) => $this->feed->react($row, $user, $input['type'] ?? 'like'),
        );
    }

    /** Count a share. Sharing again from the same account counts once. */
    public function share(Request $request, string $post): JsonResponse
    {
        $input = $request->validate(['channel' => ['required', Rule::in(FeedShare::CHANNELS)]]);
        /** @var User $user */
        $user = $request->user();
        $row = $this->findReadable($post, $user);

        if ($row === null || ! $row->isLive()) {
            return $this->notFound();
        }

        $this->feed->share($row, $user, $input['channel']);

        return $this->successResponse(data: [
            'id' => (string) $row->id,
            'shares_count' => (int) $row->refresh()->shares_count,
        ]);
    }

    public function unreact(Request $request, string $post): JsonResponse
    {
        return $this->changeReaction($request, $post, fn (FeedPost $row, User $user) => $this->feed->unreact($row, $user));
    }

    public function comments(Request $request, string $post): JsonResponse
    {
        $input = $request->validate(['after' => ['nullable', 'integer', 'min:1']]);
        /** @var User $viewer */
        $viewer = $request->user();
        $row = $this->findReadable($post, $viewer);

        if ($row === null) {
            return $this->notFound();
        }

        $isVisible = fn ($q) => $q->where('status', 'visible');
        $comments = $row->comments()
            ->whereNull('parent_id')
            ->where(fn (Builder $q): Builder => $q->where('status', 'visible')->orWhereHas('replies', $isVisible))
            ->with(['user.playerProfile', 'replies' => $isVisible, 'replies.user.playerProfile'])
            ->when($input['after'] ?? null, fn (Builder $q, mixed $after): Builder => $q->where('id', '>', (int) $after))
            ->orderBy('id')
            ->limit(self::COMMENT_PAGE_SIZE + 1)
            ->get();
        $page = $comments->take(self::COMMENT_PAGE_SIZE);

        return $this->successResponse(
            data: $page->map(fn (FeedComment $comment): array => FeedView::comment($comment, $viewer))->values()->all(),
            meta: ['next_cursor' => $comments->count() > self::COMMENT_PAGE_SIZE ? (string) $page->last()->id : null],
        );
    }

    public function storeComment(Request $request, string $post): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $row = $this->findReadable($post, $user);

        if ($row === null || ! $row->isLive()) {
            return $this->notFound();
        }

        if ($reason = $this->blockedReason($user)) {
            return $this->errorResponse($reason, code: Response::HTTP_FORBIDDEN);
        }

        $input = $request->validate([
            'body' => ['required', 'string', 'max:1000'],
            'reply_to' => ['nullable', 'integer'],
        ], $this->commentMessages());
        $replyTo = null;

        if (isset($input['reply_to'])) {
            $replyTo = $row->comments()->where('status', 'visible')->find($input['reply_to']);

            if ($replyTo === null) {
                return $this->errorResponse('That comment was removed.', code: Response::HTTP_CONFLICT);
            }

            if (FeedComment::query()->where('parent_id', $replyTo->parent_id ?? $replyTo->id)->count() >= self::MAX_REPLIES) {
                return $this->errorResponse('This thread is full. Start a new comment instead.', code: Response::HTTP_CONFLICT);
            }
        }

        $body = $this->cleanText($input['body']);
        $this->refuseSpam($user, $body, FeedComment::query()->where('user_id', $user->id)->where('feed_post_id', $row->id));
        $comment = $this->feed->comment($row, $user, $body, $replyTo);

        return $this->successResponse(
            data: FeedView::comment($comment->load('user.playerProfile'), $user),
            message: 'Comment added.',
            code: Response::HTTP_CREATED,
        );
    }

    public function updateComment(Request $request, string $comment): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $row = $this->findOwnComment($comment, $user);

        if ($row === null) {
            return $this->commentNotFound();
        }

        if ($reason = $this->blockedReason($user)) {
            return $this->errorResponse($reason, code: Response::HTTP_FORBIDDEN);
        }

        $input = $request->validate(['body' => ['required', 'string', 'max:1000']], $this->commentMessages());
        $body = $this->cleanText($input['body']);
        $this->refuseLinks($body, isTrusted: false);

        if ($body !== $row->body) {
            $row->update(['body' => $body, 'edited_at' => now()]);
        }

        return $this->successResponse(data: FeedView::comment($row->load('user.playerProfile'), $user), message: 'Comment saved.');
    }

    public function destroyComment(Request $request, string $comment): JsonResponse
    {
        $row = $this->findOwnComment($comment, $request->user());

        if ($row === null) {
            return $this->commentNotFound();
        }

        $this->feed->setCommentStatus($row, 'visible', 'deleted');

        return $this->successResponse(data: ['id' => (string) $row->id], message: 'Comment deleted.');
    }

    public function report(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $input = $request->validate([
            'subject_type' => ['required', Rule::in(['post', 'comment'])],
            'subject_id' => ['required', 'integer'],
            'reason' => ['required', Rule::in(self::REPORT_REASONS)],
            'details' => ['nullable', 'string', 'max:500'],
        ], ['reason.required' => 'Pick a reason.', 'details.max' => 'Keep the details under 500 characters.']);

        $comment = $input['subject_type'] === 'comment'
            ? FeedComment::query()->where('status', 'visible')->find($input['subject_id'])
            : null;
        $postId = $input['subject_type'] === 'post' ? $input['subject_id'] : $comment?->feed_post_id;
        $post = $postId === null ? null : $this->findReadable((string) $postId, $user);

        if ($post === null) {
            return $this->notFound();
        }

        $isOwn = $comment !== null ? (int) $comment->user_id === (int) $user->id : FeedAccess::canManage($post, $user);

        if ($isOwn) {
            return $this->errorResponse("You can't report your own post or comment.", code: Response::HTTP_CONFLICT);
        }

        // Reporting twice keeps the first report, so nobody can pile them up.
        FeedReport::query()->firstOrCreate(
            ['user_id' => $user->id, 'subject_type' => $input['subject_type'], 'subject_id' => (int) $input['subject_id']],
            ['reason' => $input['reason'], 'details' => $input['details'] ?? null, 'status' => 'open'],
        );

        return $this->successResponse(message: 'Thanks. CourtFlex will review it.', code: Response::HTTP_CREATED);
    }

    /** Suspended accounts read the feed as visitors do. */
    private function viewer(Request $request): ?User
    {
        $user = $request->user('sanctum');

        return $user instanceof User && $user->isActive() ? $user : null;
    }

    private function findReadable(string $id, ?User $viewer): ?FeedPost
    {
        if (! ctype_digit($id)) {
            return null;
        }

        $post = FeedAccess::visibleTo(FeedPost::query()->with(FeedView::WITH), $viewer)->find($id);

        if ($post !== null || $viewer === null) {
            return $post;
        }

        $hidden = FeedPost::query()->with(FeedView::WITH)->find($id);

        return $hidden !== null && FeedAccess::canManage($hidden, $viewer) ? $hidden : null;
    }

    private function findOwnComment(string $id, User $user): ?FeedComment
    {
        return FeedComment::query()
            ->where('user_id', $user->id)
            ->where('status', 'visible')
            ->whereHas('post')
            ->find($id);
    }

    /**
     * @param  Builder<FeedPost>  $query
     */
    private function whereMine(Builder $query, User $viewer): void
    {
        // Only administrators write posts, so nobody else has any.
        if (FeedAccess::identities($viewer) === []) {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->where(function (Builder $q) use ($viewer): void {
            foreach (FeedAccess::identities($viewer) as $identity) {
                $q->orWhere(fn (Builder $own): Builder => $own
                    ->where('author_type', $identity['type'])
                    ->where('author_id', (int) $identity['id']));
            }
        });
    }

    private function changeReaction(Request $request, string $post, callable $change): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $row = $this->findReadable($post, $user);

        if ($row === null || ! $row->isLive()) {
            return $this->notFound();
        }

        $change($row, $user);
        $row->refresh();

        return $this->successResponse(data: [
            'id' => (string) $row->id,
            'reactions_count' => $row->reactions_count,
            'reaction_counts' => FeedView::reactionCounts(collect([$row]))[(int) $row->id],
            'my_reaction' => $row->reactions()->where('user_id', $user->id)->value('type'),
        ]);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function linkedEvent(User $user, string $type, int $authorId, array $input): Tournament|OpenPlaySession|null
    {
        if (! isset($input['event_id'])) {
            return null;
        }

        $event = $input['event_type'] === 'tournament'
            ? Tournament::query()->find($input['event_id'])
            : OpenPlaySession::query()->find($input['event_id']);
        $isAllowed = $event !== null && FeedAccess::isOpenEvent($event) && FeedAccess::eventsFor($user, $type, $authorId)
            ->contains(fn (Tournament|OpenPlaySession $row): bool => $row::class === $event::class && $row->id === $event->id);

        if (! $isAllowed) {
            throw ValidationException::withMessages(['event_id' => 'Pick one of your upcoming public events.']);
        }

        return $event;
    }

    private function blockedReason(User $user): ?string
    {
        if ($user->email_verified_at === null) {
            return 'Verify your email address before posting.';
        }

        $restriction = FeedAccess::restrictionOn($user);

        if ($restriction === null) {
            return null;
        }

        $until = $restriction->ends_at === null
            ? ''
            : ' until '.$restriction->ends_at->setTimezone('Asia/Manila')->format('F j, Y');

        return "You can't post or comment{$until}. Reason: {$restriction->reason}";
    }

    /**
     * Fields a post may carry, for both writing and editing.
     *
     * @return array<string, list<mixed>>
     */
    private function postRules(): array
    {
        return [
            'title' => ['nullable', 'string', 'max:120'],
            'publish_at' => ['nullable', 'date'],
            'expires_at' => ['nullable', 'date', 'after:now'],
            'event_type' => ['nullable', 'required_with:event_id', Rule::in(['open_play', 'tournament'])],
            'event_id' => ['nullable', 'required_with:event_type', 'integer'],
            'court_id' => ['nullable', 'integer'],
            'cta_label' => ['nullable', 'string', 'max:40'],
            'cta_url' => ['nullable', 'string', 'max:500', function (string $attribute, mixed $value, \Closure $fail): void {
                if (! is_string($value) || ! $this->isAllowedLink($value)) {
                    $fail('Use a full https:// link, or a CourtFlex page like /tournaments/summer-open.');
                }
            }],
            'is_sponsored' => ['nullable', 'boolean'],
            'is_pinned' => ['nullable', 'boolean'],
            'priority' => ['nullable', 'integer', 'min:0', 'max:100'],
            'tags' => ['nullable', 'array', 'max:'.FeedAccess::MAX_TAGS],
            'tags.*' => ['integer', 'distinct'],
        ];
    }

    /**
     * @return array<string, string>
     */
    private function postMessages(): array
    {
        return [
            'body.required' => 'Write something first.',
            'body.max' => 'Keep the post under 2,000 characters.',
            'title.max' => 'Keep the title under 120 characters.',
            'expires_at.after' => 'End the post after it goes live.',
            'cta_label.max' => 'Keep the button label under 40 characters.',
            'tags.max' => 'Tag up to '.FeedAccess::MAX_TAGS.' people.',
            'tags.*.distinct' => 'Tag each person once.',
            'images.max' => 'Add up to 4 photos.',
            'images.*.image' => 'Use JPG, PNG or WebP photos.',
            'images.*.mimes' => 'Use JPG, PNG or WebP photos.',
            'images.*.max' => 'Keep each photo under 5 MB.',
            'images.*.uploaded' => "One of the photos didn't upload. Try a smaller one.",
            'images.*.dimensions' => 'One of the photos is too large. Use one under 4,096 pixels on each side.',
        ];
    }

    /**
     * The tagged people, checked against who may be tagged. Null when the
     * request didn't send tags, so editing leaves them as they were.
     *
     * @param  array<string, mixed>  $input
     * @return list<int>|null
     */
    private function taggedIds(array $input): ?array
    {
        if (! array_key_exists('tags', $input)) {
            return null;
        }

        $ids = array_values(array_unique(array_map('intval', $input['tags'] ?? [])));

        if ($ids !== [] && FeedAccess::taggable()->whereIn('id', $ids)->count() !== count($ids)) {
            throw ValidationException::withMessages(['tags' => 'Tag players, venue owners and organizers with an active account.']);
        }

        return $ids;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function linkedCourt(array $input): ?Court
    {
        if (! isset($input['court_id'])) {
            return null;
        }

        $court = Court::query()->find($input['court_id']);

        if ($court === null) {
            throw ValidationException::withMessages(['court_id' => "That court doesn't exist."]);
        }

        return $court;
    }

    /**
     * A button needs a link. Without a label it reads "Learn more".
     *
     * @param  array<string, mixed>  $input
     */
    private function ctaLabel(array $input): ?string
    {
        if (empty($input['cta_url'])) {
            return null;
        }

        $label = trim((string) ($input['cta_label'] ?? ''));

        return $label === '' ? 'Learn more' : $label;
    }

    private function cleanTitle(?string $title): ?string
    {
        $title = trim((string) preg_replace('/\s+/u', ' ', (string) $title));

        return $title === '' ? null : $title;
    }

    /** A full https link, or a page on CourtFlex. */
    private function isAllowedLink(string $url): bool
    {
        if (str_starts_with($url, '/') && ! str_starts_with($url, '//')) {
            return true;
        }

        return str_starts_with(strtolower($url), 'https://') && filter_var($url, FILTER_VALIDATE_URL) !== false;
    }

    private function audit(string $action, string $summary, FeedPost $post): void
    {
        AdminView::writeAudit($action, $summary, 'feed_post', (int) $post->id, Str::limit((string) ($post->title ?: $post->body), 120), null);
    }

    private function onlyAdmins(): JsonResponse
    {
        return $this->errorResponse('Only CourtFlex administrators can post on the community feed.', code: Response::HTTP_FORBIDDEN);
    }

    private function cleanText(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = (string) preg_replace('/[^\P{C}\n\x{200D}]/u', '', $text);
        $text = trim((string) preg_replace("/\n{3,}/", "\n\n", $text));

        if ($text === '') {
            throw ValidationException::withMessages(['body' => 'Write something first.']);
        }

        return $text;
    }

    /**
     * @param  Builder<FeedPost>|Builder<FeedComment>  $previous
     */
    private function refuseSpam(User $user, string $body, Builder $previous, bool $isTrusted = false): void
    {
        $this->refuseLinks($body, $isTrusted);

        if ($previous->where('body', $body)->where('created_at', '>', now()->subMinutes(10))->exists()) {
            throw ValidationException::withMessages(['body' => 'You just posted that.']);
        }
    }

    private function refuseLinks(string $body, bool $isTrusted): void
    {
        $limit = $isTrusted ? 5 : 2;

        if (preg_match_all('#(https?://|www\.)#i', $body) > $limit) {
            throw ValidationException::withMessages(['body' => "Use no more than {$limit} links."]);
        }
    }

    /**
     * @return array<string, string>
     */
    private function commentMessages(): array
    {
        return ['body.required' => 'Write a comment first.', 'body.max' => 'Keep the comment under 1,000 characters.'];
    }

    private function notFound(): JsonResponse
    {
        return $this->errorResponse("This post isn't available. It may have been removed.", code: Response::HTTP_NOT_FOUND);
    }

    private function commentNotFound(): JsonResponse
    {
        return $this->errorResponse("That comment isn't available anymore.", code: Response::HTTP_NOT_FOUND);
    }
}
