<?php

namespace App\Services\Events;

use App\Models\EventDiscussionMember;
use App\Models\EventMessage;
use App\Models\FeedRestriction;
use App\Models\OpenPlaySession;
use App\Models\Tournament;
use App\Models\User;
use App\Services\AuditLogService;
use App\Support\Events\EventRef;
use App\Support\EventVisibility;
use App\Support\FeedAccess;
use App\Support\PublicPlayer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The conversation inside an event. People in it read and write everything.
 * Anyone else who can open the event reads its announcements and updates only.
 */
class EventDiscussion
{
    public const int PER_PAGE = 30;

    public function __construct(
        private readonly EventNotifier $notifier,
        private readonly AuditLogService $auditLog,
    ) {}

    /**
     * Newest first. `before` is the oldest message the app already has.
     *
     * @return array{data: list<array<string, mixed>>, meta: array<string, mixed>}
     */
    public function page(OpenPlaySession|Tournament $event, User $viewer, ?int $before): array
    {
        $isHost = $this->canModerate($event, $viewer);
        $isIn = $isHost || EventRef::isIn($event, (int) $viewer->id);
        $rows = $this->readable($event, $isIn)
            ->with('user.playerProfile')
            ->when($before !== null, fn (Builder $q): Builder => $q->where('id', '<', $before))
            ->latest('id')
            ->limit(self::PER_PAGE + 1)
            ->get();
        $hasMore = $rows->count() > self::PER_PAGE;
        $rows = $rows->take(self::PER_PAGE);
        $member = $this->member($event, (int) $viewer->id);
        $muted = $this->mutedIds($event);

        return [
            'data' => $rows->map(fn (EventMessage $row): array => $this->payload($event, $row, $viewer, $isHost, $muted))->values()->all(),
            'meta' => [
                'next_before' => $hasMore ? (string) $rows->last()->id : null,
                'unread' => $this->unread($event, (int) $viewer->id, $isIn),
                'last_read_id' => (string) ($member?->last_read_id ?? 0),
                'can_post' => $isIn && $this->blockedReason($event, $viewer) === null,
                'can_announce' => $isHost,
                'blocked_reason' => $isIn ? $this->blockedReason($event, $viewer) : 'Join the event to write here.',
                // Outside the event only announcements and updates are shown.
                'is_member' => $isIn,
            ],
        ];
    }

    public function post(OpenPlaySession|Tournament $event, User $author, string $body, string $kind): EventMessage
    {
        $message = EventMessage::query()->create([
            'event_type' => EventVisibility::typeOf($event),
            'event_id' => $event->id,
            'user_id' => $author->id,
            'kind' => $kind,
            'body' => $body,
        ]);
        $this->markRead($event, (int) $author->id, (int) $message->id);

        if ($kind === EventMessage::KIND_ANNOUNCEMENT) {
            $this->notifier->announced($event, $message, $author);
        }

        return $message;
    }

    /** People take back their own words; hosts hide someone else's. */
    public function remove(OpenPlaySession|Tournament $event, EventMessage $message, User $by, ?string $reason): void
    {
        $isOwn = (int) $message->user_id === (int) $by->id;

        $message->update($isOwn
            ? ['status' => 'deleted']
            : ['status' => 'hidden', 'hidden_reason' => $reason, 'hidden_by' => $by->id]);

        if (! $isOwn) {
            $this->auditLog->log('event.message.hidden', $message, (int) $event->tenant_id, $by, null, ['reason' => $reason]);
        }
    }

    public function restore(OpenPlaySession|Tournament $event, EventMessage $message, User $by): void
    {
        $message->update(['status' => 'visible', 'hidden_reason' => null, 'hidden_by' => null]);
        $this->auditLog->log('event.message.restored', $message, (int) $event->tenant_id, $by);
    }

    public function mute(OpenPlaySession|Tournament $event, int $userId, User $by, bool $isMuted): void
    {
        $member = EventDiscussionMember::query()->firstOrCreate($this->memberKey($event, $userId));
        $member->update(['muted_at' => $isMuted ? now() : null, 'muted_by' => $isMuted ? $by->id : null]);
        $this->auditLog->log($isMuted ? 'event.discussion.muted' : 'event.discussion.unmuted', $member, (int) $event->tenant_id, $by, null, ['user_id' => $userId]);
    }

    public function markRead(OpenPlaySession|Tournament $event, int $userId, int $messageId): void
    {
        $member = EventDiscussionMember::query()->firstOrCreate($this->memberKey($event, $userId));

        // An older tab must not bring back what was already read.
        EventDiscussionMember::query()
            ->whereKey($member->id)
            ->where('last_read_id', '<', $messageId)
            ->update(['last_read_id' => $messageId]);
    }

    public function unread(OpenPlaySession|Tournament $event, int $userId, bool $isIn): int
    {
        return $this->readable($event, $isIn)
            ->where('status', 'visible')
            ->where('id', '>', (int) ($this->member($event, $userId)?->last_read_id ?? 0))
            ->where(fn (Builder $q): Builder => $q->whereNull('user_id')->orWhere('user_id', '!=', $userId))
            ->count();
    }

    public function canModerate(OpenPlaySession|Tournament $event, User $user): bool
    {
        return EventRef::canManage($event, (int) $user->id) || $user->isAdmin() || $user->isSysadmin();
    }

    /** Why this person can't write, or null when they can. */
    public function blockedReason(OpenPlaySession|Tournament $event, User $user): ?string
    {
        if ($this->member($event, (int) $user->id)?->muted_at !== null) {
            return 'The host turned off your messages in this event.';
        }

        $restriction = FeedAccess::restrictionOn($user);

        return $restriction instanceof FeedRestriction
            ? "CourtFlex paused your posting. Reason: {$restriction->reason}"
            : null;
    }

    /**
     * @param  Collection<int, int>  $muted
     * @return array<string, mixed>
     */
    public function payload(OpenPlaySession|Tournament $event, EventMessage $message, User $viewer, bool $isHost, ?Collection $muted = null): array
    {
        $isMine = (int) $message->user_id === (int) $viewer->id;
        $isShown = $message->status === 'visible' || ($message->status === 'hidden' && ($isHost || $isMine));
        $isAuthorHost = $message->user_id !== null && EventRef::canManage($event, (int) $message->user_id);

        return [
            'id' => (string) $message->id,
            'kind' => (string) $message->kind,
            'body' => $isShown ? (string) $message->body : null,
            'status' => (string) $message->status,
            'hidden_reason' => $isShown ? $message->hidden_reason : null,
            'author' => $message->user === null ? null : PublicPlayer::card($message->user, $isHost || $isMine || $isAuthorHost),
            'is_host' => $isAuthorHost,
            'is_mine' => $isMine,
            // Only the host learns who can't write.
            'is_author_muted' => $isHost && ($muted ?? $this->mutedIds($event))->contains((int) $message->user_id),
            'can_remove' => $message->status === 'visible' && $message->user_id !== null && ($isMine || $isHost),
            'at' => $message->created_at->toIso8601String(),
        ];
    }

    /** @return Builder<EventMessage> */
    private function readable(OpenPlaySession|Tournament $event, bool $isIn): Builder
    {
        return EventMessage::query()
            ->where('event_type', EventVisibility::typeOf($event))
            ->where('event_id', $event->id)
            ->when(! $isIn, fn (Builder $q): Builder => $q
                ->where('status', 'visible')
                ->whereIn('kind', [EventMessage::KIND_ANNOUNCEMENT, EventMessage::KIND_UPDATE]));
    }

    /** @return Collection<int, int> */
    private function mutedIds(OpenPlaySession|Tournament $event): Collection
    {
        return EventDiscussionMember::query()
            ->where('event_type', EventVisibility::typeOf($event))
            ->where('event_id', $event->id)
            ->whereNotNull('muted_at')
            ->pluck('user_id')
            ->map(fn ($id): int => (int) $id);
    }

    private function member(OpenPlaySession|Tournament $event, int $userId): ?EventDiscussionMember
    {
        return EventDiscussionMember::query()->where($this->memberKey($event, $userId))->first();
    }

    /**
     * @return array{event_type: string, event_id: int, user_id: int}
     */
    private function memberKey(OpenPlaySession|Tournament $event, int $userId): array
    {
        return ['event_type' => EventVisibility::typeOf($event), 'event_id' => (int) $event->id, 'user_id' => $userId];
    }
}
