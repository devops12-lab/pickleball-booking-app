<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Traits\ApiResponse;
use App\Models\EventMessage;
use App\Models\OpenPlaySession;
use App\Models\Tournament;
use App\Models\User;
use App\Services\Events\EventDiscussion;
use App\Support\Events\EventRef;
use App\Support\EventVisibility;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/** Messages, announcements and updates inside one session or tournament. */
class EventDiscussionController extends Controller
{
    use ApiResponse;

    public function __construct(private readonly EventDiscussion $discussion) {}

    public function index(Request $request, string $type, string $event): JsonResponse
    {
        $found = $this->openEvent($request, $type, $event);
        $data = $request->validate(['before' => ['nullable', 'integer', 'min:1']]);
        $page = $this->discussion->page($found, $request->user(), isset($data['before']) ? (int) $data['before'] : null);

        return $this->successResponse(data: $page['data'], meta: $page['meta']);
    }

    public function store(Request $request, string $type, string $event): JsonResponse
    {
        $found = $this->openEvent($request, $type, $event);
        /** @var User $user */
        $user = $request->user();
        $request->merge(['body' => trim((string) $request->input('body', ''))]);
        $data = $request->validate([
            'body' => ['required', 'string', 'max:1000'],
            'kind' => ['nullable', Rule::in([EventMessage::KIND_MESSAGE, EventMessage::KIND_ANNOUNCEMENT])],
        ], [
            'body.required' => 'Write a message first.',
            'body.max' => 'Keep it under 1,000 characters.',
            'kind.*' => 'Choose a message or an announcement.',
        ]);
        $kind = $data['kind'] ?? EventMessage::KIND_MESSAGE;
        $isHost = $this->discussion->canModerate($found, $user);

        if (! $isHost && ! EventRef::isIn($found, (int) $user->id)) {
            return $this->errorResponse('Join the event to write here.', code: Response::HTTP_FORBIDDEN);
        }

        if ($kind === EventMessage::KIND_ANNOUNCEMENT && ! $isHost) {
            return $this->errorResponse('Only the host can post announcements.', code: Response::HTTP_FORBIDDEN);
        }

        if (($reason = $this->discussion->blockedReason($found, $user)) !== null) {
            return $this->errorResponse($reason, code: Response::HTTP_FORBIDDEN);
        }

        $message = $this->discussion->post($found, $user, $data['body'], $kind);

        return $this->successResponse(
            data: $this->discussion->payload($found, $message->fresh('user.playerProfile'), $user, $isHost),
            code: Response::HTTP_CREATED,
        );
    }

    public function read(Request $request, string $type, string $event): JsonResponse
    {
        $found = $this->openEvent($request, $type, $event);
        $data = $request->validate(['message_id' => ['required', 'integer', 'min:1']]);
        // Never past the newest message, so later ones still count as unread.
        $newest = (int) $this->messages($found)->max('id');
        $this->discussion->markRead($found, (int) $request->user()->id, min($newest, (int) $data['message_id']));

        return $this->successResponse(data: ['read' => true]);
    }

    public function destroy(Request $request, string $type, string $event, int $message): JsonResponse
    {
        $found = $this->openEvent($request, $type, $event);
        $row = $this->messages($found)->where('status', 'visible')->whereNotNull('user_id')->findOrFail($message);
        /** @var User $user */
        $user = $request->user();

        if ((int) $row->user_id !== (int) $user->id && ! $this->discussion->canModerate($found, $user)) {
            return $this->errorResponse('You can only remove your own messages.', code: Response::HTTP_FORBIDDEN);
        }

        $data = $request->validate(['reason' => ['nullable', 'string', 'max:300']], ['reason.*' => 'Keep the reason under 300 characters.']);
        $this->discussion->remove($found, $row, $user, $data['reason'] ?? null);

        return $this->successResponse(data: ['removed' => (string) $row->id]);
    }

    public function restore(Request $request, string $type, string $event, int $message): JsonResponse
    {
        $found = $this->hostedEvent($request, $type, $event);
        $row = $this->messages($found)->where('status', 'hidden')->findOrFail($message);
        $this->discussion->restore($found, $row, $request->user());

        return $this->successResponse(data: ['restored' => (string) $row->id]);
    }

    public function mute(Request $request, string $type, string $event, int $user): JsonResponse
    {
        $found = $this->hostedEvent($request, $type, $event);
        User::query()->findOrFail($user);

        if (EventRef::canManage($found, $user)) {
            return $this->errorResponse("You can't turn off messages for someone who runs this event.", code: Response::HTTP_CONFLICT);
        }

        $this->discussion->mute($found, $user, $request->user(), $request->isMethod('put'));

        return $this->successResponse(data: ['muted' => $request->isMethod('put')]);
    }

    /** @return Builder<EventMessage> */
    private function messages(OpenPlaySession|Tournament $event): Builder
    {
        return EventMessage::query()
            ->where('event_type', EventVisibility::typeOf($event))
            ->where('event_id', $event->id);
    }

    /** An event this person can't open doesn't exist for them. */
    private function openEvent(Request $request, string $type, string $id): OpenPlaySession|Tournament
    {
        $event = EventRef::find($type, $id);
        abort_if($event === null || ! EventRef::canView($event, (int) $request->user()->id), Response::HTTP_NOT_FOUND, "We couldn't find that event.");

        return $event;
    }

    private function hostedEvent(Request $request, string $type, string $id): OpenPlaySession|Tournament
    {
        $event = $this->openEvent($request, $type, $id);
        abort_unless($this->discussion->canModerate($event, $request->user()), Response::HTTP_FORBIDDEN, 'Only the host can do that.');

        return $event;
    }
}
