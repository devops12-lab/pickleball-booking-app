<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\MatchLifecycleStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\OpenPlay\SaveOpenPlayGroupsRequest;
use App\Http\Traits\ApiResponse;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Services\OpenPlay\AutoPlanner;
use App\Services\OpenPlay\MatchLifecycleManager;
use App\Services\OpenPlay\PlayoffBracketEngine;
use App\Services\OpenPlay\SkillGroups;
use App\Support\Compat\Contract;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/** A session's skill groups: which courts they use and who plays in them. */
class OpenPlayGroupController extends Controller
{
    use ApiResponse;

    public function __construct(
        private readonly SkillGroups $groups,
        private readonly AutoPlanner $autoPlanner,
        private readonly MatchLifecycleManager $matches,
        private readonly PlayoffBracketEngine $playoffs,
    ) {}

    public function save(SaveOpenPlayGroupsRequest $request, OpenPlaySession $session): JsonResponse
    {
        $wasOneLine = ! $session->groups()->exists();

        try {
            $this->groups->save($session, $request->validated(), $request->user());

            if ($wasOneLine) {
                $this->dropOneLinePlans($session, (int) $request->user()->id);
            }
        } catch (RuntimeException $e) {
            return $this->exceptionResponse($e, Response::HTTP_CONFLICT);
        }

        return $this->updated($request, $session, 'Groups saved.');
    }

    /** Accept every suggested group at once. */
    public function place(Request $request, OpenPlaySession $session): JsonResponse
    {
        Gate::authorize('manage', $session);
        $placed = $this->groups->acceptSuggestions($session);

        return $this->updated($request, $session, $placed === 0
            ? 'Nobody could be placed. Move the remaining players yourself.'
            : $placed.($placed === 1 ? ' player' : ' players').' placed.');
    }

    public function assign(Request $request, OpenPlaySession $session, OpenPlayParticipant $participant): JsonResponse
    {
        Gate::authorize('manage', $session);

        if ((int) $participant->open_play_session_id !== (int) $session->id) {
            return $this->errorResponse("That player isn't in this session. Refresh and try again.", code: Response::HTTP_NOT_FOUND);
        }

        $change = $request->validate([
            'group_id' => ['sometimes', 'nullable', 'integer'],
            'level' => ['sometimes', 'nullable', 'string', Rule::in(SkillGroups::LEVELS)],
            'reason' => ['nullable', 'string', 'max:300'],
        ]);

        try {
            $this->groups->assign($session, $participant, $change, $request->user());
        } catch (RuntimeException $e) {
            return $this->exceptionResponse($e, Response::HTTP_CONFLICT);
        }

        $this->groups->settle($session->fresh());

        return $this->updated($request, $session, 'Player updated.');
    }

    /**
     * Matches planned while everyone shared one line can mix levels. Those not called yet
     * go back to the queue; players already called to a court finish their match.
     */
    private function dropOneLinePlans(OpenPlaySession $session, int $actorId): void
    {
        if (! $session->groups()->exists()) {
            return;
        }

        $session->matches()
            ->whereNull('open_play_group_id')
            ->whereIn('status', [MatchLifecycleStatus::Proposed->value, MatchLifecycleStatus::Generated->value, MatchLifecycleStatus::Reserved->value])
            ->where(fn ($query) => $query->whereNull('stage')->orWhere('stage', '!=', 'playoff'))
            ->get()
            ->each(fn (OpenPlayMatch $match) => $this->matches->voidMatch($match, 'Planned before the skill groups', $actorId));
    }

    /** New groups can mean a match is ready to go. */
    private function updated(Request $request, OpenPlaySession $session, string $message): JsonResponse
    {
        $fresh = $session->fresh();

        if ($fresh->status->acceptsMatchmaking()) {
            $this->playoffs->fillCourts($fresh);
            $this->autoPlanner->plan($fresh);
        }

        return $this->successResponse(
            data: Contract::openPlayDetail($session->fresh(), (int) $request->user()->id),
            message: $message,
        );
    }
}
