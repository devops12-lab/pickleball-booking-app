<?php

namespace App\Http\Controllers\Api\V1\Compat;

use App\Http\Controllers\Api\V1\Compat\Concerns\AuthorizesPlatformAdmin;
use App\Http\Controllers\Controller;
use App\Http\Traits\ApiResponse;
use App\Models\AuditLog;
use App\Models\FeedComment;
use App\Models\FeedPost;
use App\Models\FeedReport;
use App\Models\FeedRestriction;
use App\Models\User;
use App\Services\FeedService;
use App\Support\Compat\AdminView;
use App\Support\Compat\FeedView;
use App\Support\Compat\NotificationService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * The Super Admin's moderation desk for the community feed.
 */
class AdminFeedController extends Controller
{
    use ApiResponse, AuthorizesPlatformAdmin;

    private const PAGE_SIZE = 20;

    public function __construct(private FeedService $feed) {}

    /** Reported posts and comments, one row each however many people reported it. */
    public function reports(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessPlatformStaff()) {
            return $denied;
        }

        $input = $request->validate(['status' => ['nullable', Rule::in(['open', 'resolved'])]]);
        $isOpen = ($input['status'] ?? 'open') === 'open';

        $rows = FeedReport::query()
            ->toBase()
            ->select('subject_type', 'subject_id')
            ->selectRaw('count(*) as reports_count, max(created_at) as last_reported_at, max(id) as last_id')
            ->when($isOpen, fn ($q) => $q->where('status', 'open'), fn ($q) => $q->where('status', '!=', 'open'))
            ->groupBy('subject_type', 'subject_id')
            ->orderByDesc('last_id')
            ->paginate(self::PAGE_SIZE);

        $posts = FeedPost::withTrashed()->with(FeedView::WITH)
            ->whereIn('id', $rows->where('subject_type', 'post')->pluck('subject_id'))->get()->keyBy('id');
        $comments = FeedComment::query()->with('user')
            ->whereIn('id', $rows->where('subject_type', 'comment')->pluck('subject_id'))->get()->keyBy('id');
        $reports = $this->reportsFor($rows->getCollection(), $isOpen);

        return $this->page($rows, fn (object $row): array => [
            'subject' => $this->subject(
                (string) $row->subject_type,
                (int) $row->subject_id,
                $row->subject_type === 'post' ? $posts->get($row->subject_id) : $comments->get($row->subject_id),
            ),
            'reports_count' => (int) $row->reports_count,
            'last_reported_at' => CarbonImmutable::parse($row->last_reported_at)->toIso8601String(),
            'reports' => $reports->get($row->subject_type.':'.$row->subject_id, collect())
                ->map(fn (FeedReport $report): array => [
                    'id' => (string) $report->id,
                    'reason' => (string) $report->reason,
                    'details' => $report->details,
                    'status' => (string) $report->status,
                    'reporter' => ['id' => (string) $report->user_id, 'name' => (string) ($report->user?->name ?? 'Former member')],
                ])->values()->all(),
        ]);
    }

    /** Every post, newest first: live, scheduled, drafts, expired, archived and hidden. */
    public function posts(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessPlatformStaff()) {
            return $denied;
        }

        $input = $request->validate([
            'status' => ['nullable', Rule::in(['published', 'scheduled', 'expired', 'draft', 'archived', 'hidden'])],
            'q' => ['nullable', 'string', 'max:100'],
        ]);
        $search = trim((string) ($input['q'] ?? ''));
        $now = now();

        $rows = FeedPost::query()
            ->with(FeedView::WITH)
            ->when($input['status'] ?? null, fn (Builder $q, string $status): Builder => match ($status) {
                'published' => $q->live(),
                'scheduled' => $q->where('status', 'published')->where('published_at', '>', $now),
                'expired' => $q->where('status', 'published')->where('expires_at', '<=', $now),
                default => $q->where('status', $status),
            })
            ->when($search !== '', fn (Builder $q): Builder => $q->where(fn (Builder $match): Builder => $match
                ->where('body', 'like', "%{$search}%")
                ->orWhere('title', 'like', "%{$search}%")
                ->orWhereHas('user', fn (Builder $user): Builder => $user->where('name', 'like', "%{$search}%"))))
            ->orderByDesc('id')
            ->paginate(self::PAGE_SIZE);

        return $this->page($rows, fn (FeedPost $post): array => $this->subject('post', (int) $post->id, $post));
    }

    public function moderatePost(Request $request, string $post): JsonResponse
    {
        if ($denied = $this->denyUnlessPlatformStaff()) {
            return $denied;
        }

        $input = $this->decision($request);
        $row = FeedPost::query()->with(FeedView::WITH)->find($post);

        if ($row === null) {
            return $this->errorResponse('This post was already deleted.', code: Response::HTTP_NOT_FOUND);
        }

        $isHiding = $input['action'] === 'hide';
        [$from, $to] = $isHiding ? ['published', 'hidden'] : ['hidden', 'published'];

        $changed = DB::transaction(function () use ($row, $from, $to, $isHiding, $input): bool {
            $updated = FeedPost::query()->whereKey($row->id)->where('status', $from)
                ->update(['status' => $to, 'hidden_reason' => $isHiding ? $input['reason'] : null]);

            if ($updated !== 1) {
                return false;
            }

            if ($isHiding) {
                $this->feed->closeReports('post', (int) $row->id, 'upheld', (int) auth()->id());
            }

            $this->log($isHiding ? 'feed.post_hidden' : 'feed.post_restored', ($isHiding ? 'Hid' : 'Restored').' a post by '.FeedView::author($row)['name'], 'feed_post', $row->id, $row->body, $input['reason'] ?? null);

            return true;
        });

        if (! $changed) {
            return $this->alreadyDone($isHiding);
        }

        if ($isHiding) {
            $this->tellAuthor((int) $row->user_id, 'post', $input['reason'], $row->publicPath());
        }

        return $this->successResponse(data: $this->subject('post', (int) $row->id, $row->refresh()), message: $isHiding ? 'Post hidden.' : 'Post restored.');
    }

    public function moderateComment(Request $request, string $comment): JsonResponse
    {
        if ($denied = $this->denyUnlessPlatformStaff()) {
            return $denied;
        }

        $input = $this->decision($request);
        $row = FeedComment::query()->with('user')->where('status', '!=', 'deleted')->find($comment);

        if ($row === null) {
            return $this->errorResponse('This comment was already deleted.', code: Response::HTTP_NOT_FOUND);
        }

        $isHiding = $input['action'] === 'hide';
        [$from, $to] = $isHiding ? ['visible', 'hidden'] : ['hidden', 'visible'];

        $changed = DB::transaction(function () use ($row, $from, $to, $isHiding, $input): bool {
            if (! $this->feed->setCommentStatus($row, $from, $to, $input['reason'] ?? null)) {
                return false;
            }

            if ($isHiding) {
                $this->feed->closeReports('comment', (int) $row->id, 'upheld', (int) auth()->id());
            }

            $this->log($isHiding ? 'feed.comment_hidden' : 'feed.comment_restored', ($isHiding ? 'Hid' : 'Restored').' a comment by '.$row->user?->name, 'feed_comment', $row->id, $row->body, $input['reason'] ?? null);

            return true;
        });

        if (! $changed) {
            return $this->alreadyDone($isHiding);
        }

        if ($isHiding) {
            $this->tellAuthor((int) $row->user_id, 'comment', $input['reason'], FeedPost::publicPathFor($row->feed_post_id));
        }

        return $this->successResponse(data: $this->subject('comment', (int) $row->id, $row->refresh()), message: $isHiding ? 'Comment hidden.' : 'Comment restored.');
    }

    public function dismissReports(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessPlatformStaff()) {
            return $denied;
        }

        $input = $request->validate([
            'subject_type' => ['required', Rule::in(['post', 'comment'])],
            'subject_id' => ['required', 'integer'],
        ]);
        $closed = $this->feed->closeReports($input['subject_type'], (int) $input['subject_id'], 'dismissed', (int) auth()->id());

        if ($closed === 0) {
            return $this->errorResponse('These reports were already handled.', code: Response::HTTP_CONFLICT);
        }

        $subject = $input['subject_type'] === 'post'
            ? FeedPost::withTrashed()->find($input['subject_id'])
            : FeedComment::query()->find($input['subject_id']);
        $this->log('feed.reports_dismissed', "Kept a reported {$input['subject_type']}", 'feed_'.$input['subject_type'], $input['subject_id'], (string) $subject?->body, null);

        return $this->successResponse(message: 'Reports closed.');
    }

    public function restrictions(): JsonResponse
    {
        if ($denied = $this->denyUnlessPlatformStaff()) {
            return $denied;
        }

        $rows = FeedRestriction::query()->active()->with(['user', 'creator'])->orderByDesc('id')->paginate(self::PAGE_SIZE);

        return $this->page($rows, fn (FeedRestriction $row): array => $this->restriction($row));
    }

    public function restrict(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessPlatformStaff()) {
            return $denied;
        }

        $input = $request->validate([
            'user_id' => ['required', 'integer'],
            'reason' => ['required', 'string', 'max:300'],
            'days' => ['nullable', 'integer', 'min:1', 'max:365'],
        ], ['reason.required' => 'Give a reason. The person will see it.']);
        $user = User::query()->find($input['user_id']);

        if ($user === null) {
            return $this->errorResponse("That account doesn't exist.", code: Response::HTTP_NOT_FOUND);
        }

        if ($user->isAdmin() || $user->isSysadmin()) {
            return $this->errorResponse("Admin accounts can't be restricted.", code: Response::HTTP_CONFLICT);
        }

        $row = DB::transaction(function () use ($user, $input): FeedRestriction {
            // A new restriction replaces the one in force.
            FeedRestriction::query()->active()->where('user_id', $user->id)
                ->update(['lifted_at' => now(), 'lifted_by' => auth()->id()]);

            $row = FeedRestriction::query()->create([
                'user_id' => $user->id,
                'reason' => trim($input['reason']),
                'ends_at' => isset($input['days']) ? now()->addDays((int) $input['days']) : null,
                'created_by' => auth()->id(),
            ]);

            $length = isset($input['days']) ? Str::plural('day', (int) $input['days'], prependCount: true) : 'no end date';
            $this->log('feed.user_restricted', "Stopped {$user->name} from posting ({$length})", 'user', $user->id, $user->name, $row->reason);

            return $row;
        });

        NotificationService::notify((int) $user->id, 'platform', 'feed.restricted', "You can't post on the community feed for now", $row->reason, '/feed');

        return $this->successResponse(data: $this->restriction($row->load(['user', 'creator'])), message: 'Restriction added.', code: Response::HTTP_CREATED);
    }

    public function liftRestriction(string $restriction): JsonResponse
    {
        if ($denied = $this->denyUnlessPlatformStaff()) {
            return $denied;
        }

        $row = FeedRestriction::query()->active()->with(['user', 'creator'])->find($restriction);

        if ($row === null) {
            return $this->errorResponse('This restriction already ended.', code: Response::HTTP_CONFLICT);
        }

        $row->update(['lifted_at' => now(), 'lifted_by' => auth()->id()]);
        $this->log('feed.user_restored', "Let {$row->user?->name} post again", 'user', $row->user_id, (string) $row->user?->name, null);

        return $this->successResponse(data: $this->restriction($row), message: 'Restriction lifted.');
    }

    /** What moderators did, from the platform's audit log. */
    public function history(): JsonResponse
    {
        if ($denied = $this->denyUnlessPlatformStaff()) {
            return $denied;
        }

        $rows = AuditLog::query()->with('user')->where('action', 'like', 'feed.%')->orderByDesc('id')->paginate(self::PAGE_SIZE);

        return $this->page($rows, fn (AuditLog $log): array => [
            'id' => (string) $log->id,
            'at' => $log->created_at->toIso8601String(),
            'by' => (string) ($log->user?->name ?? 'System'),
            'summary' => (string) ($log->new_values['summary'] ?? ''),
            'about' => (string) ($log->new_values['name'] ?? ''),
            'reason' => $log->new_values['reason'] ?? null,
        ]);
    }

    /**
     * @return array{action: string, reason?: string|null}
     */
    private function decision(Request $request): array
    {
        return $request->validate([
            'action' => ['required', Rule::in(['hide', 'restore'])],
            'reason' => ['nullable', 'required_if:action,hide', 'string', 'max:300'],
        ], ['reason.required_if' => 'Give a reason. The author will see it.']);
    }

    /**
     * @param  Collection<int, object>  $rows
     * @return Collection<string, Collection<int, FeedReport>>
     */
    private function reportsFor(Collection $rows, bool $isOpen): Collection
    {
        if ($rows->isEmpty()) {
            return collect();
        }

        return FeedReport::query()
            ->with('user')
            ->when($isOpen, fn (Builder $q): Builder => $q->where('status', 'open'), fn (Builder $q): Builder => $q->where('status', '!=', 'open'))
            ->where(function (Builder $q) use ($rows): void {
                foreach ($rows->groupBy('subject_type') as $type => $group) {
                    $q->orWhere(fn (Builder $same): Builder => $same
                        ->where('subject_type', $type)
                        ->whereIn('subject_id', $group->pluck('subject_id')));
                }
            })
            ->orderByDesc('id')
            ->get()
            ->groupBy(fn (FeedReport $report): string => $report->subject_type.':'.$report->subject_id)
            // A pile-on doesn't need every row on screen.
            ->map(fn (Collection $group): Collection => $group->take(10));
    }

    /**
     * @return array<string, mixed>
     */
    private function subject(string $type, int $id, FeedPost|FeedComment|null $row): array
    {
        $isPost = $row instanceof FeedPost;
        $status = match (true) {
            $row === null, $isPost && $row->trashed() => 'deleted',
            $row->status === 'visible' => 'published',
            default => (string) $row->status,
        };

        return [
            'type' => $type,
            'id' => (string) $id,
            'post_id' => (string) ($isPost ? $id : ($row?->feed_post_id ?? '')),
            'title' => $isPost ? $row->title : null,
            'category' => $isPost ? (string) $row->category : null,
            'body' => (string) $row?->body,
            'status' => $status,
            // For posts: scheduled and expired spelled out.
            'display_status' => $isPost && ! $row->trashed() ? $row->displayStatus() : $status,
            'is_pinned' => $isPost && (bool) $row->is_pinned,
            'published_at' => $isPost ? $row->published_at?->toIso8601String() : null,
            'expires_at' => $isPost ? $row->expires_at?->toIso8601String() : null,
            'tags_count' => $isPost ? $row->tags->count() : 0,
            'reactions_count' => $isPost ? (int) $row->reactions_count : 0,
            'comments_count' => $isPost ? (int) $row->comments_count : 0,
            'shares_count' => $isPost ? (int) $row->shares_count : 0,
            'hidden_reason' => $row?->hidden_reason,
            'posted_as' => $isPost && $row->author_type !== 'user' ? FeedView::author($row)['name'] : null,
            'author' => $row?->user === null ? null : ['id' => (string) $row->user_id, 'name' => (string) $row->user->name],
            'images' => $isPost ? $row->images->map(fn ($image): string => FeedView::imageUrl((string) $image->path))->all() : [],
            'created_at' => $row?->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function restriction(FeedRestriction $row): array
    {
        return [
            'id' => (string) $row->id,
            'user' => ['id' => (string) $row->user_id, 'name' => (string) ($row->user?->name ?? '')],
            'reason' => (string) $row->reason,
            'ends_at' => $row->ends_at?->toIso8601String(),
            'created_at' => $row->created_at->toIso8601String(),
            'created_by' => (string) ($row->creator?->name ?? 'CourtFlex'),
        ];
    }

    private function log(string $action, string $summary, string $type, int|string $id, string $about, ?string $reason): void
    {
        AdminView::writeAudit($action, $summary, $type, (int) $id, Str::limit($about, 120), $reason);
    }

    private function tellAuthor(int $userId, string $what, string $reason, string $link): void
    {
        NotificationService::notify($userId, 'platform', 'feed.hidden', "CourtFlex hid your {$what}", "Reason: {$reason}", $link);
    }

    private function alreadyDone(bool $isHiding): JsonResponse
    {
        return $this->errorResponse($isHiding ? 'This is already hidden.' : 'This is already showing.', code: Response::HTTP_CONFLICT);
    }

    private function page(LengthAwarePaginator $rows, callable $view): JsonResponse
    {
        return $this->successResponse(
            data: collect($rows->items())->map($view)->values()->all(),
            meta: ['page' => $rows->currentPage(), 'pages' => $rows->lastPage(), 'total' => $rows->total()],
        );
    }
}
