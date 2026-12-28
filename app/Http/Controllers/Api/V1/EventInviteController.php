<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Traits\ApiResponse;
use App\Models\EventInvite;
use App\Models\OpenPlaySession;
use App\Models\Tournament;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\Events\EventNotifier;
use App\Support\Events\EventRef;
use App\Support\EventVisibility;
use App\Support\PublicPlayer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Who a host lets into an event that isn't open to everyone. */
class EventInviteController extends Controller
{
    use ApiResponse;

    private const int MAX = 200;

    public function __construct(
        private readonly EventNotifier $notifier,
        private readonly AuditLogService $auditLog,
    ) {}

    public function index(Request $request, string $type, string $event): JsonResponse
    {
        return $this->successResponse(data: $this->list($this->hostedEvent($request, $type, $event)));
    }

    public function store(Request $request, string $type, string $event): JsonResponse
    {
        $found = $this->hostedEvent($request, $type, $event);
        $data = $request->validate([
            'user_ids' => ['required', 'array', 'min:1', 'max:50'],
            'user_ids.*' => ['integer', 'distinct'],
        ], ['user_ids.*' => 'Choose up to 50 players at a time.']);
        $people = User::query()
            ->whereIn('id', $data['user_ids'])
            ->whereHas('playerProfile')
            ->where(fn ($active) => $active->whereNull('account_status')->orWhere('account_status', 'active'))
            ->get();

        if ($people->count() !== count($data['user_ids'])) {
            return $this->errorResponse(
                message: 'One of these players can no longer be invited. Choose again.',
                errors: ['user_ids' => ['One of these players can no longer be invited. Choose again.']],
                code: Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        if ($this->invites($found)->where('source', EventInvite::SOURCE_INVITE)->whereNotIn('user_id', $people->modelKeys())->count() + $people->count() > self::MAX) {
            return $this->errorResponse('You can invite up to '.self::MAX.' players to one event.', code: Response::HTTP_CONFLICT);
        }

        /** @var User $host */
        $host = $request->user();

        foreach ($people as $person) {
            // Someone who came by link is now invited for good.
            EventInvite::query()->updateOrCreate(
                ['event_type' => EventVisibility::typeOf($found), 'event_id' => $found->id, 'user_id' => $person->id],
                ['source' => EventInvite::SOURCE_INVITE, 'invited_by' => $host->id],
            );
            $this->notifier->invited($found, (int) $person->id, $host);
        }

        $this->auditLog->log('event.invited', $found, (int) $found->tenant_id, $host, null, ['user_ids' => $people->modelKeys()]);

        return $this->successResponse(data: $this->list($found), code: Response::HTTP_CREATED);
    }

    /** Someone who already joined keeps their place; only the way in closes. */
    public function destroy(Request $request, string $type, string $event, int $user): JsonResponse
    {
        $found = $this->hostedEvent($request, $type, $event);
        $this->invites($found)->where('user_id', $user)->delete();
        $this->auditLog->log('event.invite_removed', $found, (int) $found->tenant_id, $request->user(), ['user_id' => $user]);

        return $this->successResponse(data: $this->list($found));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function list(OpenPlaySession|Tournament $event): array
    {
        $joined = EventRef::playerIds($event);

        return $this->invites($event)
            ->where('source', EventInvite::SOURCE_INVITE)
            ->with('user.playerProfile')
            ->latest('id')
            ->get()
            ->map(fn (EventInvite $invite): array => [
                'player' => PublicPlayer::card($invite->user, true),
                'joined' => in_array((int) $invite->user_id, $joined, true),
                'invited_at' => $invite->created_at->toIso8601String(),
            ])
            ->all();
    }

    /** @return Builder<EventInvite> */
    private function invites(OpenPlaySession|Tournament $event): Builder
    {
        return EventInvite::query()
            ->where('event_type', EventVisibility::typeOf($event))
            ->where('event_id', $event->id);
    }

    private function hostedEvent(Request $request, string $type, string $id): OpenPlaySession|Tournament
    {
        $event = EventRef::find($type, $id);
        abort_if($event === null || ! EventRef::canView($event, (int) $request->user()->id), Response::HTTP_NOT_FOUND, "We couldn't find that event.");
        abort_unless(EventRef::canManage($event, (int) $request->user()->id), Response::HTTP_FORBIDDEN, 'Only the host can invite players.');

        return $event;
    }
}
