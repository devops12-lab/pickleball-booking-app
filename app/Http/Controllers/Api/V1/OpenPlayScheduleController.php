<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\OpenPlay\ScheduleRequest;
use App\Http\Traits\ApiResponse;
use App\Models\OpenPlaySchedule;
use App\Models\OpenPlayScheduleMatch;
use App\Models\OpenPlaySession;
use App\Services\OpenPlay\AutoPlanner;
use App\Services\OpenPlay\RoundSchedules;
use App\Support\Compat\Contract;
use App\Support\OpenPlay\ScheduleView;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/** Round-robin schedules for a session and its skill groups. */
class OpenPlayScheduleController extends Controller
{
    use ApiResponse;

    public function __construct(
        private readonly RoundSchedules $schedules,
        private readonly AutoPlanner $autoPlanner,
    ) {}

    /** The rounds being played. Anyone who can open the session can read them. */
    public function show(Request $request, OpenPlaySession $session): JsonResponse
    {
        $viewerId = $request->user('sanctum')?->id;

        $token = $request->query('token');

        if (! Contract::canViewOpenPlay($session, $viewerId, is_string($token) ? $token : null)) {
            return $this->errorResponse('Session not found.', code: Response::HTTP_NOT_FOUND);
        }

        return $this->successResponse(data: ScheduleView::saved($session, $viewerId));
    }

    /** Builds without saving anything. */
    public function preview(ScheduleRequest $request, OpenPlaySession $session): JsonResponse
    {
        $people = $this->schedules->people(new OpenPlaySchedule(['open_play_session_id' => $session->id]));
        $courtNames = ScheduleView::courtNames($session);

        return $this->successResponse(data: array_map(
            fn (array $line): array => ScheduleView::draft(
                $this->schedules->draft($session, $this->schedules->groupOf($session, $line['group_id'] ?? null), $line),
                $people,
                $courtNames,
            ),
            $request->validated('lines'),
        ));
    }

    public function save(ScheduleRequest $request, OpenPlaySession $session): JsonResponse
    {
        try {
            $this->schedules->save($session, $request->validated('lines'), $request->user());
        } catch (RuntimeException $e) {
            return $this->exceptionResponse($e, Response::HTTP_CONFLICT);
        }

        return $this->updated($session, 'Schedule saved.');
    }

    public function destroy(Request $request, OpenPlaySession $session): JsonResponse
    {
        Gate::authorize('manage', $session);
        $request->validate(['group_id' => ['nullable', 'integer']]);
        $this->schedules->remove($session, $this->schedules->groupOf($session, $request->input('group_id')), $request->user());

        return $this->updated($session, 'Schedule removed. Matches come from the queue again.');
    }

    public function act(OpenPlaySession $session, OpenPlayScheduleMatch $slot, string $action): JsonResponse
    {
        Gate::authorize('manage', $session);
        $slot->loadMissing('schedule');

        if ((int) $slot->schedule->open_play_session_id !== (int) $session->id || $slot->schedule->ended_at !== null) {
            return $this->errorResponse("That match isn't on this schedule. Refresh and try again.", code: Response::HTTP_NOT_FOUND);
        }

        try {
            $action === 'play'
                ? $this->autoPlanner->playSlot($session, $slot)
                : $this->schedules->skip($session, $slot, $action === 'skip');
        } catch (RuntimeException $e) {
            return $this->exceptionResponse($e, Response::HTTP_CONFLICT);
        }

        return $this->updated($session, match ($action) {
            'play' => 'Players called.',
            'skip' => 'Match skipped.',
            default => 'Match put back.',
        });
    }

    /** A changed schedule can mean a match is ready to go. */
    private function updated(OpenPlaySession $session, string $message): JsonResponse
    {
        $fresh = $session->fresh();

        if ($fresh->status->acceptsMatchmaking()) {
            $this->autoPlanner->plan($fresh);
        }

        return $this->successResponse(data: ScheduleView::saved($session->fresh(), (int) auth()->id()), message: $message);
    }
}
