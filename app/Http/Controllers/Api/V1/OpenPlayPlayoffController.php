<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\AutomationMode;
use App\Enums\MatchLifecycleStatus;
use App\Http\Controllers\Controller;
use App\Http\Traits\ApiResponse;
use App\Models\OpenPlayGroup;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlaySession;
use App\Services\OpenPlay\AutomationLogger;
use App\Services\OpenPlay\AutoPlanner;
use App\Services\OpenPlay\MatchmakingEngine;
use App\Services\OpenPlay\PlayoffBracketEngine;
use App\Services\OpenPlay\PlayoffTeamGenerator;
use App\Services\OpenPlay\QualificationService;
use App\Services\OpenPlay\SessionFeasibilityValidator;
use App\Support\Compat\QueueView;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * REST endpoints for Open Play Automation, Semi-Auto Recommendations,
 * Qualifying Standings Snapshots, Playoff Team Generation, and Playoff Brackets.
 */
class OpenPlayPlayoffController extends Controller
{
    use ApiResponse;

    public function __construct(
        private readonly SessionFeasibilityValidator $feasibilityValidator,
        private readonly AutoPlanner $autoPlanner,
        private readonly MatchmakingEngine $matchmakingEngine,
        private readonly QualificationService $qualificationService,
        private readonly PlayoffTeamGenerator $playoffTeamGenerator,
        private readonly PlayoffBracketEngine $playoffBracketEngine,
        private readonly AutomationLogger $automationLogger,
    ) {}

    /**
     * Validate session configuration feasibility before saving.
     */
    public function validateConfig(Request $request): JsonResponse
    {
        $report = $this->feasibilityValidator->validate($request->all());

        return $this->successResponse(data: $report);
    }

    /**
     * Update automation mode, pause state, matchmaking strategy, qualifying limits, or playoff config.
     */
    public function updateAutomation(Request $request, OpenPlaySession $session): JsonResponse
    {
        Gate::authorize('manage', $session);

        $validated = $request->validate([
            'automation_mode' => ['sometimes', 'string', 'in:manual,semi_auto,full_auto'],
            'automation_paused' => ['sometimes', 'boolean'],
            'match_format' => ['sometimes', 'string', 'in:fair_queue,fifo,random_fair,random,winners_stay,winners_vs_winners,king_of_court,round_robin,skill_based'],
            'min_qualifying_games' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:50'],
            'max_qualifying_games' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:50'],
            'max_consecutive_games' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:20'],
            'min_rest_minutes' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:120'],
            'playoff_config' => ['sometimes', 'nullable', 'array'],
        ]);

        $changes = [];
        foreach ($validated as $key => $value) {
            $session->{$key} = $value;
            $changes[$key] = $value;
        }
        $session->save();

        $this->automationLogger->record(
            $session,
            'automation_settings_updated',
            $request->user()->id,
            $changes,
        );

        // If switching to Semi-Auto or Full-Auto while unpaused and live, immediately plan!
        if (
            $session->status->acceptsMatchmaking()
            && ! $session->automation_paused
            && $session->automationMode() !== AutomationMode::Manual
        ) {
            $this->autoPlanner->plan($session->fresh());
        }

        return $this->successResponse(
            data: [
                'automation_mode' => $session->automationMode()->value,
                'automation_paused' => (bool) $session->automation_paused,
                'competition_stage' => $session->competitionStage()->value,
                'match_format' => $session->match_format,
                'min_qualifying_games' => $session->min_qualifying_games,
                'max_qualifying_games' => $session->max_qualifying_games,
                'max_consecutive_games' => $session->max_consecutive_games,
                'min_rest_minutes' => $session->min_rest_minutes,
                'playoff_config' => $session->playoff_config,
            ],
            message: 'Automation settings updated.',
        );
    }

    /**
     * List pending Semi-Automatic match recommendations.
     */
    public function recommendations(Request $request, OpenPlaySession $session): JsonResponse
    {
        Gate::authorize('manage', $session);

        $session->loadMissing(['participants.user.playerProfile']);
        $participantMap = $session->participants->keyBy('id');

        $proposals = $session->matches()
            ->where('status', MatchLifecycleStatus::Proposed->value)
            ->with('court')
            ->orderBy('proposed_at')
            ->get()
            ->map(function (OpenPlayMatch $match) use ($participantMap): array {
                $formatSide = fn (array $ids): array => collect($ids)
                    ->map(function ($id) use ($participantMap): array {
                        $p = $participantMap->get((int) $id);

                        return $p ? QueueView::player($p) : ['id' => (string) $id, 'name' => 'Player'];
                    })
                    ->values()
                    ->all();

                return [
                    'id' => (string) $match->id,
                    'match_number' => (int) $match->match_number,
                    'court_id' => $match->court_id !== null ? (string) $match->court_id : null,
                    'court_name' => $match->court?->name,
                    'team_a' => $formatSide($match->team_a ?? []),
                    'team_b' => $formatSide($match->team_b ?? []),
                    'proposed_at' => $match->proposed_at?->toIso8601String(),
                ];
            })
            ->values()
            ->all();

        return $this->successResponse(data: $proposals);
    }

    /**
     * Approve a Semi-Automatic recommendation, reserve a court, and call the players.
     */
    public function approveRecommendation(
        Request $request,
        OpenPlaySession $session,
        OpenPlayMatch $match,
    ): JsonResponse {
        Gate::authorize('manage', $session);

        if ((int) $match->open_play_session_id !== (int) $session->id) {
            return $this->errorResponse("That match isn't part of this session. Refresh and try again.", code: Response::HTTP_NOT_FOUND);
        }

        $validated = $request->validate([
            'court_id' => ['nullable', 'integer'],
        ]);

        try {
            $approved = $this->autoPlanner->approveProposal(
                $match,
                isset($validated['court_id']) ? (int) $validated['court_id'] : null,
                $request->user()->id,
            );

            return $this->successResponse(
                data: [
                    'match_id' => (string) $approved->id,
                    'court_id' => $approved->court_id !== null ? (string) $approved->court_id : null,
                    'status' => $approved->status->value,
                ],
                message: 'Recommendation approved and players called.',
            );
        } catch (RuntimeException $e) {
            return $this->exceptionResponse($e, Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    /**
     * Dismiss a Semi-Automatic recommendation and return players to the waiting queue.
     */
    public function dismissRecommendation(
        Request $request,
        OpenPlaySession $session,
        OpenPlayMatch $match,
    ): JsonResponse {
        Gate::authorize('manage', $session);

        if ((int) $match->open_play_session_id !== (int) $session->id) {
            return $this->errorResponse("That match isn't part of this session. Refresh and try again.", code: Response::HTTP_NOT_FOUND);
        }

        try {
            $this->matchmakingEngine->dismissProposal($match);
            $this->automationLogger->record(
                $session,
                'proposal_dismissed',
                $request->user()->id,
                ['match_id' => $match->id],
            );

            return $this->successResponse(message: 'Recommendation dismissed.');
        } catch (RuntimeException $e) {
            return $this->exceptionResponse($e, Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    /**
     * Return qualifying progress and tiebreaker-ranked standings.
     */
    public function qualifyingStatus(Request $request, OpenPlaySession $session): JsonResponse
    {
        Gate::authorize('viewPlayers', $session);

        $group = $this->group($request, $session);

        return $this->successResponse(data: [
            'status' => $this->qualificationService->qualifyingStatus($session, $group),
            'standings' => $this->qualificationService->standings($session, $group)->values()->all(),
        ]);
    }

    /**
     * Freeze qualifying standings into an immutable qualification snapshot.
     */
    public function freezeQualifying(Request $request, OpenPlaySession $session): JsonResponse
    {
        Gate::authorize('manage', $session);

        $validated = $request->validate([
            'qualify_count' => ['nullable', 'integer', 'min:2', 'max:64'],
            'force' => ['nullable', 'boolean'],
        ]);

        try {
            $snapshot = $this->qualificationService->freezeStandings(
                $session,
                $request->user()->id,
                isset($validated['qualify_count']) ? (int) $validated['qualify_count'] : null,
                (bool) ($validated['force'] ?? false),
                $this->group($request, $session),
            );

            return $this->successResponse(
                data: [
                    'snapshot_id' => (string) $snapshot->id,
                    'qualify_count' => (int) $snapshot->qualify_count,
                    'qualified_ids' => $snapshot->qualified_ids,
                    'standings_snapshot' => $snapshot->standings_snapshot,
                    'frozen_at' => $snapshot->frozen_at?->toIso8601String(),
                ],
                message: 'Qualifying standings frozen.',
                code: Response::HTTP_CREATED,
            );
        } catch (RuntimeException $e) {
            return $this->exceptionResponse($e, Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    /**
     * Generate seeded playoff teams from the frozen qualification snapshot.
     */
    public function generatePlayoffTeams(Request $request, OpenPlaySession $session): JsonResponse
    {
        Gate::authorize('manage', $session);

        $validated = $request->validate([
            'pairing_strategy' => ['nullable', 'string', 'in:balanced_seed,ranked,random,skill_balanced'],
            'qualify_count' => ['nullable', 'integer', 'min:2', 'max:64'],
        ]);

        try {
            $teams = $this->playoffTeamGenerator->generateTeams(
                $session,
                $validated['pairing_strategy'] ?? null,
                $request->user()->id,
                isset($validated['qualify_count']) ? (int) $validated['qualify_count'] : null,
                $this->group($request, $session),
            );

            return $this->successResponse(
                data: [
                    'teams' => $teams->map(fn ($t): array => [
                        'id' => (string) $t->id,
                        'name' => $t->name,
                        'seed' => (int) $t->seed,
                        'members' => $t->members->map(fn ($m): array => [
                            'participant_id' => (string) $m->open_play_participant_id,
                            'user_id' => (string) ($m->participant?->user_id ?? ''),
                            'name' => $m->participant?->user?->name ?? 'Player',
                        ])->values()->all(),
                    ])->values()->all(),
                ],
                message: 'Playoff teams generated.',
                code: Response::HTTP_CREATED,
            );
        } catch (RuntimeException $e) {
            return $this->exceptionResponse($e, Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    /**
     * Two players trade places in the draft teams, before the bracket is made.
     */
    public function swapPlayoffPlayers(Request $request, OpenPlaySession $session): JsonResponse
    {
        Gate::authorize('manage', $session);

        $validated = $request->validate([
            'participant_ids' => ['required', 'array', 'size:2'],
            'participant_ids.*' => ['required', 'integer', 'distinct'],
        ], ['participant_ids.*' => 'Choose two players to swap.']);
        $group = $this->group($request, $session);

        try {
            [$one, $two] = array_map('intval', array_values($validated['participant_ids']));
            $this->playoffTeamGenerator->swap($session, $one, $two, $request->user()->id, $group);

            return $this->successResponse(
                data: $this->playoffBracketEngine->bracketPayload($session->fresh(), $group?->fresh()),
                message: 'Players swapped.',
            );
        } catch (RuntimeException $e) {
            return $this->exceptionResponse($e, Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    /**
     * The host's own teams, from the players who got through.
     */
    public function choosePlayoffTeams(Request $request, OpenPlaySession $session): JsonResponse
    {
        Gate::authorize('manage', $session);

        $validated = $request->validate([
            'teams' => ['required', 'array', 'min:2', 'max:32'],
            'teams.*' => ['required', 'array', 'size:2'],
            'teams.*.*' => ['required', 'integer'],
        ], ['teams.*' => 'Put two players on every team.']);
        $group = $this->group($request, $session);

        try {
            $teams = array_map(fn (array $ids): array => array_map('intval', array_values($ids)), array_values($validated['teams']));
            $this->playoffTeamGenerator->chooseTeams($session, $teams, $request->user()->id, $group);

            return $this->successResponse(
                data: $this->playoffBracketEngine->bracketPayload($session->fresh(), $group?->fresh()),
                message: 'Teams saved.',
            );
        } catch (RuntimeException $e) {
            return $this->exceptionResponse($e, Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    /**
     * Generate the playoff bracket (Single Elim, Double Elim, or Championship Only).
     */
    public function generatePlayoffBracket(Request $request, OpenPlaySession $session): JsonResponse
    {
        Gate::authorize('manage', $session);

        $validated = $request->validate([
            'qualify_count' => ['nullable', 'integer', 'min:2', 'max:64'],
            'pairing_strategy' => ['nullable', 'string', 'in:balanced_seed,ranked,random,skill_balanced'],
        ]);

        $group = $this->group($request, $session);

        try {
            $this->playoffBracketEngine->generateBracket(
                $session,
                $request->user()->id,
                isset($validated['qualify_count']) ? (int) $validated['qualify_count'] : null,
                $validated['pairing_strategy'] ?? null,
                $group,
            );

            return $this->successResponse(
                data: $this->playoffBracketEngine->bracketPayload($session->fresh(), $group?->fresh()),
                message: 'Playoff bracket generated.',
                code: Response::HTTP_CREATED,
            );
        } catch (RuntimeException $e) {
            return $this->exceptionResponse($e, Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    /**
     * Read the current playoff bracket and championship podium (authorized participants & managers).
     */
    public function bracket(Request $request, OpenPlaySession $session): JsonResponse
    {
        Gate::authorize('viewPlayers', $session);

        return $this->successResponse(
            data: $this->playoffBracketEngine->bracketPayload($session, $this->group($request, $session)),
        );
    }

    /** The skill group a request is about, or null for the whole session. */
    private function group(Request $request, OpenPlaySession $session): ?OpenPlayGroup
    {
        $request->validate(['group_id' => [
            'nullable',
            'integer',
            Rule::exists('open_play_groups', 'id')->where('open_play_session_id', $session->id),
        ]], ['group_id.*' => 'Choose a group in this session.']);

        return $request->filled('group_id')
            ? OpenPlayGroup::query()->with('courts')->findOrFail($request->integer('group_id'))
            : null;
    }

    /**
     * Read the automation audit trail for this session.
     */
    public function automationLogs(Request $request, OpenPlaySession $session): JsonResponse
    {
        Gate::authorize('manage', $session);

        $logs = $session->automationLogs()
            ->with('actor:id,name')
            ->latest('id')
            ->limit(100)
            ->get()
            ->map(fn ($log): array => [
                'id' => (string) $log->id,
                'event_type' => $log->action,
                'stage' => $log->stage,
                'actor_name' => $log->actor?->name ?? 'System',
                'payload' => $log->payload,
                'created_at' => $log->created_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        return $this->successResponse(data: $logs);
    }
}
