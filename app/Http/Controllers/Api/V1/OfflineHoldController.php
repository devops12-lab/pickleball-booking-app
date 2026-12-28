<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Traits\ApiResponse;
use App\Models\OfflineEventHold;
use App\Models\OpenPlaySession;
use App\Models\Tournament;
use App\Models\User;
use App\Services\Sync\OfflineHoldService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * Which device runs an event offline. `GET` asks, `POST` takes or renews the
 * hold (or takes it over), `DELETE` gives it up.
 */
class OfflineHoldController extends Controller
{
    use ApiResponse;

    public function __construct(private readonly OfflineHoldService $holds) {}

    public function show(Request $request): JsonResponse
    {
        [$event, $input] = $this->event($request);
        if ($event instanceof JsonResponse) {
            return $event;
        }

        /** @var User $user */
        $user = $request->user();
        $hold = $this->holds->current(OfflineHoldService::typeOf($event), (int) $event->id);

        return $this->successResponse(data: $this->payload($hold, $input['device_id'], $this->holds->canHold($user, $event)));
    }

    public function store(Request $request): JsonResponse
    {
        [$event, $input] = $this->event($request, [
            'device_label' => ['nullable', 'string', 'max:80'],
            'take_over' => ['sometimes', 'boolean'],
        ]);
        if ($event instanceof JsonResponse) {
            return $event;
        }

        /** @var User $user */
        $user = $request->user();

        if (! $this->holds->canHold($user, $event)) {
            return $this->errorResponse('Only the people who run this event can run it offline.', code: Response::HTTP_FORBIDDEN);
        }

        $result = $this->holds->acquire($user, $input['device_id'], $input['device_label'] ?? null, $event, (bool) ($input['take_over'] ?? false));

        if ($result['status'] === 'held_elsewhere') {
            $who = OfflineHoldService::view($result['hold']);

            return $this->errorResponse(
                message: "{$who['user_name']} is running this offline on another device".($who['device_label'] ? " ({$who['device_label']})" : '').'. Take over to run it here.',
                errors: ['hold' => [$this->payload($result['hold'], $input['device_id'], true)]],
                code: Response::HTTP_CONFLICT,
            );
        }

        return $this->successResponse(
            data: $this->payload($result['hold'], $input['device_id'], true) + ['status' => $result['status']],
            message: $result['status'] === 'renewed' ? 'This device still runs the event offline.' : 'This device now runs the event offline.',
        );
    }

    public function destroy(Request $request): JsonResponse
    {
        [$event, $input] = $this->event($request);
        if ($event instanceof JsonResponse) {
            return $event;
        }

        /** @var User $user */
        $user = $request->user();
        $this->holds->release($user, $input['device_id'], $event);

        return $this->successResponse(data: $this->payload(null, $input['device_id'], $this->holds->canHold($user, $event)));
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array{0: OpenPlaySession|Tournament|JsonResponse, 1: array<string, mixed>}
     */
    private function event(Request $request, array $extra = []): array
    {
        $input = $request->validate([
            'event_type' => ['required', Rule::in([OfflineEventHold::EVENT_OPEN_PLAY, OfflineEventHold::EVENT_TOURNAMENT])],
            'event_id' => ['required', 'integer', 'min:1'],
            'device_id' => ['required', 'string', 'max:64'],
            ...$extra,
        ]);

        $event = $input['event_type'] === OfflineEventHold::EVENT_OPEN_PLAY
            ? OpenPlaySession::query()->find($input['event_id'])
            : Tournament::query()->find($input['event_id']);

        if ($event === null) {
            return [$this->errorResponse("We couldn't find that event. It may have been removed.", code: Response::HTTP_NOT_FOUND), $input];
        }

        return [$event, $input];
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(?OfflineEventHold $hold, string $deviceId, bool $canHold): array
    {
        return [
            'can_hold' => $canHold,
            'held_here' => $hold !== null && $hold->device_id === $deviceId,
            'hold' => $hold === null ? null : OfflineHoldService::view($hold),
        ];
    }
}
