<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\MatchLifecycleStatus;
use App\Enums\ParticipantState;
use App\Enums\RotationStrategy;
use App\Enums\SessionStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\OpenPlay\StoreOpenPlaySessionRequest;
use App\Http\Requests\OpenPlay\UpdateOpenPlaySessionRequest;
use App\Http\Traits\ApiResponse;
use App\Models\Club;
use App\Models\Court;
use App\Models\GameMatch;
use App\Models\MatchResultSubmission;
use App\Models\OpenPlayCourtAllocation;
use App\Models\OpenPlayFeePayment;
use App\Models\OpenPlayFeeRefund;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Models\OpenPlayTeam;
use App\Models\OpenPlayTeamMember;
use App\Models\Tenant;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\BookingAvailabilityService;
use App\Services\Events\CompletionChecks;
use App\Services\Events\SessionDiscovery;
use App\Services\EventVenueService;
use App\Services\OpenPlay\AutoBracket;
use App\Services\OpenPlay\AutoPlanner;
use App\Services\OpenPlay\CoHosts;
use App\Services\OpenPlay\CourtAllocator;
use App\Services\OpenPlay\FixedPairs;
use App\Services\OpenPlay\HostingRules;
use App\Services\OpenPlay\LeaderboardService;
use App\Services\OpenPlay\MatchLifecycleManager;
use App\Services\OpenPlay\MatchmakingEngine;
use App\Services\OpenPlay\MatchResultCorrector;
use App\Services\OpenPlay\ParticipantManager;
use App\Services\OpenPlay\PlayoffBracketEngine;
use App\Services\OpenPlay\PostMatchProcessor;
use App\Services\OpenPlay\QualificationService;
use App\Services\OpenPlay\QueueManager;
use App\Services\OpenPlay\Registrations;
use App\Services\OpenPlay\RoundSchedules;
use App\Services\OpenPlay\SessionCovers;
use App\Services\OpenPlay\SessionManager;
use App\Services\OpenPlay\ShareService;
use App\Services\OpenPlay\SkillGroups;
use App\Services\OpenPlay\Strategies\SkillBasedStrategy;
use App\Services\OrganizerCourtBookings;
use App\Services\UmpireAssignmentManager;
use App\Support\Compat\Contract;
use App\Support\Compat\NotificationService;
use App\Support\Compat\PlayerBookingView;
use App\Support\Compat\SessionListMemo;
use App\Support\Events\EventCard;
use App\Support\Events\EventFilters;
use App\Support\EventVisibility;
use App\Support\OpenPlay\DashboardView;
use App\Support\OpenPlay\GroupView;
use App\Support\OpenPlay\JoinRules;
use App\Support\OpenPlay\Matchup;
use App\Support\OpenPlay\PublicBoardView;
use App\Support\OpenPlay\ResultConflictException;
use App\Support\OpenPlay\RetriesTransactions;
use App\Support\OpenPlay\ScheduleView;
use App\Support\PublicPlayer;
use App\Support\UmpireDirectory;
use App\Support\UmpireOverlapException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Laravel\Sanctum\PersonalAccessToken;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * REST API controller for the revamped Open Play session management.
 *
 * Uses the new service layer (SessionManager, ParticipantManager, MatchmakingEngine, etc.)
 * and the OpenPlaySessionPolicy for authorization.
 */
class OpenPlaySessionController extends Controller
{
    use ApiResponse;
    use RetriesTransactions;

    /** The most a list without pages returns. */
    private const int UNPAGED_LIMIT = 500;

    public function __construct(
        private readonly SessionManager $sessionManager,
        private readonly ParticipantManager $participantManager,
        private readonly MatchmakingEngine $matchmakingEngine,
        private readonly AutoPlanner $autoPlanner,
        private readonly MatchLifecycleManager $matchLifecycleManager,
        private readonly PostMatchProcessor $postMatchProcessor,
        private readonly MatchResultCorrector $matchResultCorrector,
        private readonly CourtAllocator $courtAllocator,
        private readonly DashboardView $dashboardView,
        private readonly LeaderboardService $leaderboardService,
        private readonly PublicBoardView $publicBoardView,
        private readonly ShareService $shareService,
        private readonly SessionDiscovery $discovery,
        private readonly CompletionChecks $completionChecks,
        private readonly AuditLogService $auditLog,
        private readonly BookingAvailabilityService $availability,
        private readonly UmpireAssignmentManager $umpires,
        private readonly OrganizerCourtBookings $courtBookings,
        private readonly HostingRules $hosting,
        private readonly EventVenueService $eventVenues,
        private readonly SkillGroups $skillGroups,
        private readonly CoHosts $coHosts,
        private readonly SessionCovers $covers,
        private readonly Registrations $registrations,
    ) {}

    // â”€â”€â”€ Session Lifecycle â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€

    public function start(Request $request, OpenPlaySession $session): JsonResponse
    {
        Gate::authorize('manage', $session);

        if ($this->courtBookings->isMissingCourts($session)) {
            return $this->errorResponse($this->courtBookings->missingMessage($session), code: Response::HTTP_CONFLICT);
        }

        if ($session->getRawOriginal('status') === 'pending_approval') {
            return $this->errorResponse('This session is waiting for the venue to approve it.', code: Response::HTTP_CONFLICT);
        }

        try {
            $this->sessionManager->start($session, $request->user()->id);
            $queued = $this->participantManager->activateCheckedInParticipants($session->fresh());

            $freshSession = $session->fresh();
            $playoffCfg = is_array($freshSession->playoff_config) ? $freshSession->playoff_config : [];
            $autoBracket = app(AutoBracket::class);
            $this->skillGroups->settle($freshSession);
            $bracketNotes = $autoBracket->startStraight($freshSession, $request->user()->id);
            $freshSession = $freshSession->fresh();
            $autoImmediatePlayoffs = ! empty($playoffCfg['enabled'])
                && ($playoffCfg['entry'] ?? null) === null
                && AutoBracket::hasSettledPairs($freshSession)
                && ($playoffCfg['auto_generate'] ?? true)
                && $freshSession->min_qualifying_games === null
                && $freshSession->max_qualifying_games === null;

            $playoffGenerated = false;
            if ($autoImmediatePlayoffs) {
                $planned = collect();
                try {
                    app(QualificationService::class)->freezeStandings($freshSession, $request->user()->id);
                    $planned = app(PlayoffBracketEngine::class)->generateBracket($freshSession->fresh(), $request->user()->id);
                    $playoffGenerated = $planned->isNotEmpty();
                } catch (RuntimeException $e) {
                    Log::info('Immediate playoff bracket auto-generation skipped on start', [
                        'session_id' => $freshSession->id,
                        'reason' => $e->getMessage(),
                    ]);
                    $planned = $this->autoPlanner->plan($freshSession->fresh());
                }
            } else {
                $planned = $this->autoPlanner->plan($freshSession);
                $playoffGenerated = $freshSession->matches()->where('stage', 'playoff')->exists();
            }

            $message = 'Session started.';

            if ($queued > 0) {
                $message .= ' '.$queued.' player(s) queued.';
            } else {
                $message .= ' Nobody is checked in yet. Check players in and matches start on their own.';
            }

            if ($playoffGenerated) {
                $message .= ' The bracket is ready.';
            } elseif ($planned->isNotEmpty()) {
                $message .= ' '.$planned->count().' match(es) planned.';
            }

            if ($bracketNotes !== []) {
                $message .= ' '.implode(' ', $bracketNotes);
            }

            return $this->successResponse(
                data: [
                    'status' => $session->fresh()->status->value,
                    'queued_players' => $queued,
                    'planned_matches' => $planned->count(),
                    'playoff_bracket_generated' => $playoffGenerated,
                ],
                message: $message,
            );
        } catch (RuntimeException $e) {
            return $this->exceptionResponse($e, Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    public function pause(Request $request, OpenPlaySession $session): JsonResponse
    {
        Gate::authorize('manage', $session);

        try {
            $this->sessionManager->pause($session, $request->user()->id);

            return $this->successResponse(
                data: ['status' => $session->status->value],
                message: 'Session paused.',
            );
        } catch (RuntimeException $e) {
            return $this->exceptionResponse($e, Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    public function resume(Request $request, OpenPlaySession $session): JsonResponse
    {
        Gate::authorize('manage', $session);

        try {
            $this->sessionManager->resume($session, $request->user()->id);

            return $this->successResponse(
                data: ['status' => $session->status->value],
                message: 'Session resumed.',
            );
        } catch (RuntimeException $e) {
            return $this->exceptionResponse($e, Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    public function complete(Request $request, OpenPlaySession $session): JsonResponse
    {
        Gate::authorize('manage', $session);

        try {
            $this->completionChecks->assertCanComplete($session, $request->boolean('skip_playoffs'));
            $this->sessionManager->complete($session, $request->user()->id);
            $this->auditLog->log('open_play.session.completed', $session, (int) $session->tenant_id, $request->user(), null, [
                'skip_playoffs' => $request->boolean('skip_playoffs'),
            ]);

            return $this->successResponse(
                data: ['status' => $session->fresh()->status->value],
                message: 'Session completed.',
            );
        } catch (ResultConflictException $e) {
            return $this->exceptionResponse($e, Response::HTTP_CONFLICT);
        } catch (RuntimeException $e) {
            return $this->exceptionResponse($e, Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    // â”€â”€â”€ Dashboard & Read Endpoints â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€

    public function dashboard(Request $request, OpenPlaySession $session): JsonResponse
    {
        Gate::authorize('manage', $session);

        // Opening the live console fills any free court with waiting players.
        if ($session->status->acceptsMatchmaking()) {
            try {
                $this->autoPlanner->plan($session);
            } catch (Throwable $e) {
                Log::warning('Dashboard auto-plan failed', [
                    'session_id' => $session->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $this->successResponse(
            data: $this->dashboardView->build($session->fresh()),
        );
    }

    /**
     * Where the signed-in player is in a live session: on a court, up next, or
     * their place in the queue. Only their own status comes back, never the
     * host's console; `null` when they aren't playing in it.
     */
    public function myStatus(Request $request, OpenPlaySession $session): JsonResponse
    {
        $userId = (int) $request->user()->id;

        if (! $session->status->isActive() || ! EventVisibility::isInSession($session, $userId)) {
            return $this->successResponse(data: null);
        }

        $board = $this->dashboardView->build($session);
        $isMine = fn (array $match): bool => collect([...($match['team_a'] ?? []), ...($match['team_b'] ?? [])])
            ->contains(fn (array $player): bool => (int) $player['id'] === $userId);

        foreach ($board['courts'] as $court) {
            if (($court['current_match'] ?? null) !== null && $isMine($court['current_match'])) {
                return $this->successResponse(data: ['state' => 'on_court', 'court_name' => $court['court_name']]);
            }
        }

        foreach ($board['up_next'] as $match) {
            if ($isMine($match)) {
                return $this->successResponse(data: ['state' => 'up_next', 'court_name' => $match['court_name'] ?? null]);
            }
        }

        $place = collect($board['queue']['participants'] ?? [])
            ->first(fn (array $entry): bool => (int) ($entry['player']['id'] ?? 0) === $userId && $entry['position'] > 0);

        return $this->successResponse(data: $place === null
            ? ['state' => 'waiting']
            : ['state' => 'queued', 'position' => $place['position'], 'games_played' => $place['games_played']]);
    }

    public function courtStatus(Request $request, OpenPlaySession $session): JsonResponse
    {
        Gate::authorize('manage', $session);

        $allocations = $this->courtAllocator->getCourtStatus($session);

        return $this->successResponse(
            data: $allocations->map(fn ($a) => [
                'court_id' => (string) $a->court_id,
                'court_name' => (string) ($a->court?->name ?? 'Court'),
                'status' => $a->status->value,
                'current_match_id' => $a->current_match_id ? (string) $a->current_match_id : null,
            ])->values()->all(),
        );
    }

    public function standings(Request $request, OpenPlaySession $session): JsonResponse
    {
        Gate::authorize('viewPlayers', $session);

        return $this->successResponse(
            data: $this->leaderboardService->entries($session)->all(),
        );
    }

    /**
     * The complete leaderboard: every registered participant, with filters,
     * search, sorting and pagination.
     */
    public function leaderboard(Request $request, OpenPlaySession $session): JsonResponse
    {
        Gate::authorize('viewPlayers', $session);

        return $this->successResponse(
            data: $this->leaderboardService->build($session, [
                'filter' => $request->string('filter')->toString(),
                'search' => $request->string('search')->toString(),
                'sort' => $request->string('sort')->toString(),
                'direction' => $request->string('direction')->toString(),
                'page' => $request->integer('page', 1),
                'per_page' => $request->integer('per_page', LeaderboardService::DEFAULT_PER_PAGE),
            ]),
        );
    }

    // â”€â”€â”€ Matchmaking â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€

    public function matchmake(Request $request, OpenPlaySession $session): JsonResponse
    {
        Gate::authorize('manage', $session);

        if (! $session->status->acceptsMatchmaking()) {
            return $this->errorResponse(
                'Start or resume the session before making matches.',
                code: Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        try {
            // Sessions started before court allocations existed still get one per court.
            $this->courtAllocator->initializeCourts($session);

            $availableCourts = $this->courtAllocator->availableCourtCount($session);

            if ($availableCourts === 0) {
                return $this->successResponse(
                    data: ['matches' => [], 'count' => 0],
                    message: 'No free court right now. Start or finish the current match first.',
                );
            }

            $planned = $this->autoPlanner->plan($session);

            $created = $planned->map(fn (OpenPlayMatch $match): array => [
                'match_id' => (string) $match->id,
                'team_a' => $match->team_a,
                'team_b' => $match->team_b,
                'court_id' => $match->court_id ? (string) $match->court_id : null,
                'warnings' => [],
            ])->values()->all();

            return $this->successResponse(
                data: ['matches' => $created, 'count' => count($created)],
                message: count($created) > 0
                    ? count($created).' matchup(s) generated.'
                    : $this->noMatchMessage($session->fresh()),
            );
        } catch (QueryException $e) {
            report($e);

            return $this->errorResponse(
                'CourtFlex is busy right now. Try again in a moment.',
                code: Response::HTTP_SERVICE_UNAVAILABLE,
            );
        } catch (Throwable $e) {
            return $this->exceptionResponse($e, Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    /** Why no match was made, so a host isn't left looking at a free court. */
    private function noMatchMessage(OpenPlaySession $session): string
    {
        $schedules = collect(ScheduleView::live($session));

        if ($schedules->isNotEmpty() && $schedules->every(fn (array $line): bool => $line['open'] === 0)) {
            return 'Every match on the schedule has been played. Add more rounds in Schedule.';
        }

        if ($schedules->isNotEmpty()) {
            return 'The next matches on the schedule are waiting for their players or a court.';
        }

        $alone = FixedPairs::withoutPartner($session)->count();

        if ($alone >= 2) {
            return "{$alone} players need a partner. Pair them so they can play.";
        }

        if ($session->groups()->exists()) {
            $short = collect(GroupView::live($session))->filter(fn (array $group): bool => $group['short_by'] > 0)->pluck('name');

            return $short->isEmpty()
                ? 'No group has a free court and enough players waiting.'
                : 'Not enough players in '.$short->join(', ', ' and ').'. Move players in, or change the groups.';
        }

        if ($session->rotationStrategy() === RotationStrategy::SkillBased && ! SkillBasedStrategy::allowsMixedSkill($session)) {
            return 'Not enough players of the same level are waiting. Add a match by hand to mix levels.';
        }

        return 'Not enough waiting players to make a match.';
    }

    public function createManualMatch(Request $request, OpenPlaySession $session): JsonResponse
    {
        Gate::authorize('manage', $session);

        if (! $session->status->acceptsMatchmaking()) {
            return $this->errorResponse(
                'Start or resume the session before assigning players.',
                code: Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        $isSingles = ($session->play_mode ?? 'doubles') === 'singles';
        $playersPerMatch = $isSingles ? 2 : 4;

        $validated = $request->validate([
            // No court means an upcoming match: the court is picked when it is called.
            'court_id' => ['nullable', 'integer'],
            'participant_ids' => ['required', 'array', 'size:'.$playersPerMatch],
            'participant_ids.*' => ['required', 'integer', 'distinct'],
            // The planned match this one is, when a device followed the schedule offline.
            'schedule_match_id' => ['nullable', 'integer'],
        ]);

        try {
            $ids = $validated['participant_ids'];

            if ($isSingles) {
                $matchup = new Matchup(
                    teamA: [(int) $ids[0]],
                    teamB: [(int) $ids[1]],
                );
            } else {
                $matchup = new Matchup(
                    teamA: [(int) $ids[0], (int) $ids[3]],
                    teamB: [(int) $ids[1], (int) $ids[2]],
                );
            }

            $courtId = isset($validated['court_id']) ? (int) $validated['court_id'] : null;

            $chosen = $courtId === null ? null : $this->courtAllocator->findAllocation($session, $courtId);

            if ($chosen !== null && ($chosen->hold_status !== null || $chosen->status->isHeld())) {
                throw new RuntimeException('That court takes no new matches now. Open it first, or choose another court.');
            }

            $groupId = $this->skillGroups->forMatch($session, $matchup->allPlayerIds(), $courtId);
            $match = $this->matchmakingEngine->reserveMatchup($session, $matchup, $courtId, $groupId);

            if (isset($validated['schedule_match_id'])) {
                app(RoundSchedules::class)->attach($session, (int) $validated['schedule_match_id'], $match);
            }

            if ($courtId !== null) {
                $this->courtAllocator->initializeCourts($session);
                $allocation = $this->courtAllocator->findAllocation($session, $courtId);

                if ($allocation !== null && $allocation->status->value === 'available') {
                    // Court is free: place the match directly on the court and call the players.
                    $reserved = $this->courtAllocator->reserveCourt($session, $courtId);
                    $this->courtAllocator->assignCourt($reserved, $match);
                    $this->matchmakingEngine->confirmReservation($match->fresh() ?? $match);
                } else {
                    // Court is busy ("Queue Next"): prioritize this match for when that court frees up.
                    $match->queued_next_at = now();
                    $match->save();
                    $this->umpires->matchQueued($match);
                }
            }

            $fresh = $match->fresh() ?? $match;

            return $this->successResponse(
                data: [
                    'match_id' => (string) $fresh->id,
                    'team_a' => $fresh->team_a,
                    'team_b' => $fresh->team_b,
                    'court_id' => $fresh->court_id ? (string) $fresh->court_id : null,
                ],
                message: 'Players assigned.',
                code: Response::HTTP_CREATED,
            );
        } catch (QueryException $e) {
            report($e);

            return $this->errorResponse(
                'CourtFlex is busy right now. Try again in a moment.',
                code: Response::HTTP_SERVICE_UNAVAILABLE,
            );
        } catch (Throwable $e) {
            return $this->exceptionResponse($e, Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    // â”€â”€â”€ Participant Actions â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€

    public function checkIn(
        Request $request,
        OpenPlaySession $session,
        OpenPlayParticipant $participant,
    ): JsonResponse {
        Gate::authorize('manage', $session);
        if ((int) $participant->open_play_session_id !== (int) $session->id) {
            return $this->errorResponse("That player isn't in this session. Refresh and try again.", code: Response::HTTP_NOT_FOUND);
        }

        try {
            $this->participantManager->checkIn($participant, $request->user()->id);

            return $this->successResponse(
                data: Contract::openPlayDetail($session->fresh(), (int) $request->user()->id),
                message: 'Player checked in.',
            );
        } catch (RuntimeException $e) {
            return $this->exceptionResponse($e, Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    public function moveUpParticipant(
        Request $request,
        OpenPlaySession $session,
        OpenPlayParticipant $participant,
    ): JsonResponse {
        Gate::authorize('manage', $session);
        if ((int) $participant->open_play_session_id !== (int) $session->id) {
            return $this->errorResponse("That player isn't in this session. Refresh and try again.", code: Response::HTTP_NOT_FOUND);
        }

        try {
            app(QueueManager::class)->moveUp($session, $participant);

            return $this->successResponse(message: 'Player moved up in the queue.');
        } catch (RuntimeException $e) {
            return $this->exceptionResponse($e, Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    public function restParticipant(
        Request $request,
        OpenPlaySession $session,
        OpenPlayParticipant $participant,
    ): JsonResponse {
        Gate::authorize('manage', $session);
        if ((int) $participant->open_play_session_id !== (int) $session->id) {
            return $this->errorResponse("That player isn't in this session. Refresh and try again.", code: Response::HTTP_NOT_FOUND);
        }

        try {
            $this->participantManager->rest($participant, $request->user()->id);

            return $this->successResponse(message: 'Player is resting.');
        } catch (RuntimeException $e) {
            return $this->exceptionResponse($e, Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    public function returnParticipant(
        Request $request,
        OpenPlaySession $session,
        OpenPlayParticipant $participant,
    ): JsonResponse {
        Gate::authorize('manage', $session);
        if ((int) $participant->open_play_session_id !== (int) $session->id) {
            return $this->errorResponse("That player isn't in this session. Refresh and try again.", code: Response::HTTP_NOT_FOUND);
        }

        try {
            $this->participantManager->returnFromRest($participant, $request->user()->id);

            return $this->successResponse(message: 'Player is back in the queue.');
        } catch (RuntimeException $e) {
            return $this->exceptionResponse($e, Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    public function withdrawParticipant(
        Request $request,
        OpenPlaySession $session,
        OpenPlayParticipant $participant,
    ): JsonResponse {
        Gate::authorize('manage', $session);
        if ((int) $participant->open_play_session_id !== (int) $session->id) {
            return $this->errorResponse("That player isn't in this session. Refresh and try again.", code: Response::HTTP_NOT_FOUND);
        }

        try {
            $this->participantManager->withdraw($participant, $request->user()->id);

            return $this->successResponse(message: 'Player removed from the session.');
        } catch (RuntimeException $e) {
            return $this->exceptionResponse($e, Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    // ─── Match Actions ───────────────────────────────────────────

    public function callMatch(
        Request $request,
        OpenPlaySession $session,
        OpenPlayMatch $match,
    ): JsonResponse {
        Gate::authorize('manage', $session);
        if ((int) $match->open_play_session_id !== (int) $session->id) {
            return $this->errorResponse("That match isn't part of this session. Refresh and try again.", code: Response::HTTP_NOT_FOUND);
        }

        try {
            // An upcoming match has no court yet, so give it a free one first.
            if ($this->courtAllocator->findByMatch($match) === null) {
                $this->courtAllocator->initializeCourts($session);

                if ($this->courtAllocator->availableCourtCount($session, $this->skillGroups->courtsFor($match)) === 0) {
                    // Every court is busy: put this match at the front of the line
                    // so it takes the next court that frees up.
                    $match->queued_next_at = now();
                    $match->save();

                    return $this->successResponse(
                        data: ['queued' => true, 'match_id' => (string) $match->id],
                        message: $this->busyCourtMessage($session),
                    );
                }

                $allocation = $this->courtAllocator->reserveCourt(
                    $session,
                    $match->court_id !== null ? (int) $match->court_id : null,
                    $this->skillGroups->courtsFor($match),
                );
                $this->courtAllocator->assignCourt($allocation, $match);
            }

            $match->refresh();
            $this->matchmakingEngine->confirmReservation($match);
            $match->refresh()->loadMissing('court');

            // The caller announces the court by name, so send the one we picked.
            return $this->successResponse(
                data: ['court_name' => $match->court?->name],
                message: 'Match called.',
            );
        } catch (RuntimeException $e) {
            return $this->exceptionResponse($e, Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    /**
     * Say which court is busy, so the organizer knows what to finish first.
     */
    private function busyCourtMessage(OpenPlaySession $session): string
    {
        $busy = $this->courtAllocator->getCourtStatus($session)
            ->first(fn ($allocation): bool => $allocation->currentMatch !== null);

        if ($busy === null) {
            return 'No free court right now. Start or finish the current match first.';
        }

        return sprintf(
            'Every court is busy, so this match is next in line. %s is playing match %d.',
            (string) ($busy->court?->name ?? 'The court'),
            (int) $busy->currentMatch->id,
        );
    }

    public function assignCourt(
        Request $request,
        OpenPlaySession $session,
        OpenPlayMatch $match,
    ): JsonResponse {
        Gate::authorize('manage', $session);
        if ((int) $match->open_play_session_id !== (int) $session->id) {
            return $this->errorResponse("That match isn't part of this session. Refresh and try again.", code: Response::HTTP_NOT_FOUND);
        }

        $request->validate(['court_id' => 'required|integer']);

        try {
            $allocation = $this->courtAllocator->findAllocation($session, (int) $request->input('court_id'));

            if ($allocation === null) {
                return $this->errorResponse('Court not found in this session.', code: Response::HTTP_NOT_FOUND);
            }

            if ((int) $allocation->current_match_id === (int) $match->id) {
                return $this->successResponse(message: 'Court assigned.');
            }

            if ($allocation->status->isHeld()) {
                throw new RuntimeException('That court is '.mb_strtolower($allocation->status->label()).'. Open it first, or choose another court.');
            }

            $this->skillGroups->checkCourt($session, $match->open_play_group_id, (int) $allocation->court_id);

            DB::transaction(function () use ($session, $match, $allocation): void {
                $reserved = $this->courtAllocator->reserveCourt($session, (int) $allocation->court_id);

                // The allocator falls back to another free court, which isn't
                // the one the host picked.
                if ((int) $reserved->court_id !== (int) $allocation->court_id) {
                    throw new RuntimeException('That court is busy. Finish its match first, or choose another court.');
                }

                $previous = $this->courtAllocator->findByMatch($match);

                if ($previous !== null) {
                    $this->courtAllocator->releaseCourt($previous);
                }

                $this->courtAllocator->assignCourt($reserved, $match);
            });
            $this->autoPlanner->plan($session->fresh());

            return $this->successResponse(message: 'Court assigned.');
        } catch (RuntimeException $e) {
            return $this->exceptionResponse($e, Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    public function startMatch(
        Request $request,
        OpenPlaySession $session,
        OpenPlayMatch $match,
    ): JsonResponse {
        Gate::authorize('manage', $session);
        if ((int) $match->open_play_session_id !== (int) $session->id) {
            return $this->errorResponse("That match isn't part of this session. Refresh and try again.", code: Response::HTTP_NOT_FOUND);
        }

        try {
            // If starting an upcoming match that does not hold a court yet, assign a free court first.
            if ($this->courtAllocator->findByMatch($match) === null) {
                $this->courtAllocator->initializeCourts($session);
                if ($this->courtAllocator->availableCourtCount($session, $this->skillGroups->courtsFor($match)) === 0) {
                    return $this->errorResponse(
                        'No free court available. Finish an active match before starting this one.',
                        code: Response::HTTP_UNPROCESSABLE_ENTITY,
                    );
                }

                $allocation = $this->courtAllocator->reserveCourt(
                    $session,
                    $match->court_id !== null ? (int) $match->court_id : null,
                    $this->skillGroups->courtsFor($match),
                );
                $this->courtAllocator->assignCourt($allocation, $match);
                $match->refresh();
            }

            $gameMatch = $this->matchLifecycleManager->startMatch($match, $request->user());
            $fresh = $match->fresh();

            return $this->successResponse(
                data: [
                    'match_id' => (string) $match->id,
                    'game_match_id' => $gameMatch !== null ? (string) $gameMatch->id : null,
                    'scoring_mode' => (string) ($fresh?->scoring_mode ?? 'live_scorer'),
                    'scorer_tag' => $fresh?->scorer_tag,
                ],
                message: 'Match started.',
            );
        } catch (QueryException $e) {
            report($e);

            return $this->errorResponse(
                'The match could not start because CourtFlex is busy. Try again in a moment.',
                code: Response::HTTP_SERVICE_UNAVAILABLE,
            );
        } catch (RuntimeException $e) {
            return $this->exceptionResponse($e, Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    /**
     * Search active registered users eligible to be assigned as Live Scorer
     * (player, owner/club_owner, staff/club_staff, organizer, admin/sysadmin).
     */
    public function eligibleScorers(Request $request, OpenPlaySession $session): JsonResponse
    {
        Gate::authorize('manage', $session);

        return $this->successResponse(
            data: UmpireDirectory::search((string) $request->query('search', ''))
                ->map(UmpireDirectory::payload(...))
                ->all(),
        );
    }

    /**
     * Assign court-level default scoring mode and referee/umpire/scorer.
     * Applies to every subsequent match on this court and any current match on it.
     */
    public function assignCourtScorer(
        Request $request,
        OpenPlaySession $session,
        Court $court,
    ): JsonResponse {
        Gate::authorize('manage', $session);

        $validated = $request->validate([
            'scoring_mode' => ['required', 'in:manual,live_scorer'],
            'scorer_user_id' => ['nullable', 'integer'],
            'scorer_tag' => ['nullable', 'string', 'max:80'],
            'allow_overlap' => ['sometimes', 'boolean'],
        ]);

        $mode = (string) $validated['scoring_mode'];
        $scorerUser = null;
        $scorerTag = null;

        if ($mode === 'live_scorer') {
            if (! empty($validated['scorer_user_id'])) {
                $scorerUser = UmpireDirectory::find((int) $validated['scorer_user_id']);
                if ($scorerUser === null) {
                    return $this->errorResponse(
                        'Choose someone with an active CourtFlex account.',
                        code: Response::HTTP_UNPROCESSABLE_ENTITY,
                    );
                }
            }
        } else {
            $scorerTag = isset($validated['scorer_tag']) ? trim((string) $validated['scorer_tag']) : null;
            if ($scorerTag === '') {
                $scorerTag = null;
            }
        }

        $this->courtAllocator->initializeCourts($session);

        $allocation = OpenPlayCourtAllocation::query()
            ->where('open_play_session_id', $session->id)
            ->where('court_id', $court->id)
            ->firstOrFail();

        try {
            DB::transaction(function () use ($request, $session, $court, $allocation, $mode, $scorerUser, $scorerTag): void {
                $actorId = (int) $request->user()->id;
                $this->umpires->assign($session, $court, $scorerUser, $actorId, $request->boolean('allow_overlap'));

                $allocation->scoring_mode = $mode;
                $allocation->scorer_user_id = $scorerUser?->id;
                $allocation->scorer_tag = $scorerTag;
                $allocation->save();

                $currentMatch = $this->openMatchOnCourt($allocation);

                if ($currentMatch !== null && UmpireAssignmentManager::canChangeUmpire($currentMatch)) {
                    $currentMatch->scoring_mode = $mode;
                    $currentMatch->scorer_user_id = $scorerUser?->id;
                    $currentMatch->scorer_tag = $scorerTag;
                    $currentMatch->save();

                    $this->handLiveMatchToScorer($currentMatch, $session, $scorerUser, $actorId);
                }
            });
        } catch (UmpireOverlapException $e) {
            return $this->errorResponse(
                $e->getMessage(),
                errors: ['allow_overlap' => [$e->getMessage()]],
                code: Response::HTTP_CONFLICT,
            );
        } catch (ResultConflictException $e) {
            return $this->exceptionResponse($e, Response::HTTP_CONFLICT);
        }

        return $this->successResponse(
            data: [
                'court_id' => (string) $court->id,
                'scoring_mode' => $allocation->scoring_mode,
                'scorer_tag' => $allocation->scorer_tag,
                'scorer' => $scorerUser !== null ? [
                    'id' => (string) $scorerUser->id,
                    'name' => $scorerUser->name,
                    'role_label' => UmpireDirectory::roleLabel($scorerUser),
                ] : null,
            ],
            message: 'Court scorer assignment saved.',
        );
    }

    /**
     * Assign or override scoring mode and referee/umpire/scorer for a specific match.
     */
    public function assignMatchScorer(
        Request $request,
        OpenPlaySession $session,
        OpenPlayMatch $match,
    ): JsonResponse {
        Gate::authorize('manage', $session);

        if ((int) $match->open_play_session_id !== (int) $session->id) {
            return $this->errorResponse("That match isn't part of this session. Refresh and try again.", code: Response::HTTP_NOT_FOUND);
        }

        $validated = $request->validate([
            'scoring_mode' => ['required', 'in:manual,live_scorer'],
            'scorer_user_id' => ['nullable', 'integer'],
            'scorer_tag' => ['nullable', 'string', 'max:80'],
        ]);

        $mode = (string) $validated['scoring_mode'];
        $scorerUser = null;
        $scorerTag = null;

        if ($mode === 'live_scorer') {
            if (! empty($validated['scorer_user_id'])) {
                $scorerUser = UmpireDirectory::find((int) $validated['scorer_user_id']);
                if ($scorerUser === null) {
                    return $this->errorResponse(
                        'Choose someone with an active CourtFlex account.',
                        code: Response::HTTP_UNPROCESSABLE_ENTITY,
                    );
                }
            }
        } else {
            $scorerTag = isset($validated['scorer_tag']) ? trim((string) $validated['scorer_tag']) : null;
            if ($scorerTag === '') {
                $scorerTag = null;
            }
        }

        $match->scoring_mode = $mode;
        $match->scorer_user_id = $mode === 'live_scorer' ? $scorerUser?->id : null;
        $match->scorer_tag = $mode === 'manual' ? $scorerTag : null;
        $match->save();

        $liveGameMatchId = $this->handLiveMatchToScorer($match, $session, $scorerUser, (int) $request->user()->id);

        if ($mode === 'live_scorer' && $scorerUser !== null && (int) $scorerUser->id !== (int) $request->user()->id) {
            $courtLink = $match->court_id !== null
                ? $session->courtScorePath($match->court)
                : $session->publicPath();

            NotificationService::notify(
                (int) $scorerUser->id,
                'matches',
                'scorer_assigned',
                $liveGameMatchId !== null ? 'Assigned as match scorer' : 'Assigned as match referee/scorer',
                $liveGameMatchId !== null
                    ? "{$request->user()->name} assigned you to score a match in {$session->title}. Tap to open Live Scorer."
                    : "{$request->user()->name} assigned you as referee/scorer for a match in {$session->title}. Tap to open the court scorer.",
                $liveGameMatchId !== null
                    ? $session->matchPath(GameMatch::query()->findOrFail($liveGameMatchId))
                    : $courtLink,
            );
        }

        return $this->successResponse(
            data: [
                'match_id' => (string) $match->id,
                'scoring_mode' => $match->scoring_mode,
                'scorer_tag' => $match->scorer_tag,
                'scorer' => $scorerUser !== null ? [
                    'id' => (string) $scorerUser->id,
                    'name' => $scorerUser->name,
                    'role_label' => UmpireDirectory::roleLabel($scorerUser),
                ] : null,
            ],
            message: 'Match scorer assignment saved.',
        );
    }

    /**
     * Resolve the current live scoring match for a specific court in an Open Play session.
     * Used when an assigned umpire/referee/scorer taps their court assignment notification.
     */
    public function courtLiveMatch(
        Request $request,
        OpenPlaySession $session,
        Court $court,
    ): JsonResponse {
        $viewerId = (int) $request->user()->id;
        $allocation = OpenPlayCourtAllocation::query()
            ->with(['currentMatch.gameMatch'])
            ->where('open_play_session_id', $session->id)
            ->where('court_id', $court->id)
            ->first();

        $match = $allocation === null ? null : $this->openMatchOnCourt($allocation);

        $isAssignedScorer = ($allocation !== null && (int) $allocation->scorer_user_id === $viewerId)
            || ($match !== null && (int) $match->scorer_user_id === $viewerId);

        if (! $isAssignedScorer) {
            Gate::authorize('view', $session);
        }

        $gameMatchId = $match?->match_id !== null ? (string) $match->match_id : null;

        return $this->successResponse(
            data: [
                'session_id' => (string) $session->id,
                'session_title' => $session->title,
                'court_id' => (string) $court->id,
                'court_name' => $court->name,
                'scoring_mode' => $match?->scoring_mode ?? $allocation?->scoring_mode ?? 'live_scorer',
                'scorer_user_id' => $match?->scorer_user_id !== null
                    ? (string) $match->scorer_user_id
                    : ($allocation?->scorer_user_id !== null ? (string) $allocation->scorer_user_id : null),
                'open_play_match_id' => $match !== null ? (string) $match->id : null,
                'match_status' => $match?->status?->value,
                'game_match_id' => $gameMatchId,
                'live_url' => $match?->gameMatch !== null ? $session->matchPath($match->gameMatch) : null,
            ],
        );
    }

    /**
     * The match on a court, or else the unfinished one that is waiting for it.
     */
    private function openMatchOnCourt(OpenPlayCourtAllocation $allocation): ?OpenPlayMatch
    {
        $current = $allocation->currentMatch;

        if ($current !== null && ! $current->status->isTerminal()) {
            return $current;
        }

        return OpenPlayMatch::query()
            ->with('gameMatch')
            ->where('open_play_session_id', $allocation->open_play_session_id)
            ->where('court_id', $allocation->court_id)
            ->whereNotIn('status', [
                MatchLifecycleStatus::Completed,
                MatchLifecycleStatus::Cancelled,
                MatchLifecycleStatus::Voided,
            ])
            ->orderByRaw('CASE WHEN match_id IS NOT NULL THEN 0 ELSE 1 END')
            ->latest('id')
            ->first();
    }

    /**
     * Give a match that is being scored to its new scorer. Without one it goes
     * back to the host, so a removed scorer can't add points or a result.
     *
     * @return int|null The live match's id when a scorer now has it.
     */
    private function handLiveMatchToScorer(
        OpenPlayMatch $match,
        OpenPlaySession $session,
        ?User $scorerUser,
        int $actorId,
    ): ?int {
        $gameMatch = $match->gameMatch;

        if ($gameMatch === null) {
            return null;
        }

        $gameMatch->scorer_id = $scorerUser?->id ?? $session->host_id ?? $actorId;
        $gameMatch->save();

        return $scorerUser === null ? null : (int) $gameMatch->id;
    }

    public function scoreMatch(
        Request $request,
        OpenPlaySession $session,
        OpenPlayMatch $match,
    ): JsonResponse {
        Gate::authorize('score', $session);
        if ((int) $match->open_play_session_id !== (int) $session->id) {
            return $this->errorResponse("That match isn't part of this session. Refresh and try again.", code: Response::HTTP_NOT_FOUND);
        }

        $request->validate([
            'event_uuid' => 'required|string',
            'type' => 'required|string',
            'winner' => 'nullable|integer',
        ]);

        try {
            $event = $this->matchLifecycleManager->recordScore(
                $match,
                $request->input('event_uuid'),
                $request->input('type'),
                $request->input('winner'),
                $request->user()->id,
            );

            return $this->successResponse(
                data: ['event_id' => (string) $event->id],
            );
        } catch (RuntimeException $e) {
            return $this->exceptionResponse($e, Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    public function completeMatch(
        Request $request,
        OpenPlaySession $session,
        OpenPlayMatch $match,
    ): JsonResponse {
        Gate::authorize('manage', $session);
        if ((int) $match->open_play_session_id !== (int) $session->id) {
            return $this->errorResponse("That match isn't part of this session. Refresh and try again.", code: Response::HTTP_NOT_FOUND);
        }

        try {
            $hasManualScores = $request->has('team_a_score') || $request->has('team_b_score');
            $isNewResult = true;

            if ($request->boolean('walkover')) {
                // One playoff team can't play, so the host sends the other one through.
                $request->validate(['winner_side' => ['required', 'integer', 'in:0,1']]);

                if ($match->stage !== 'playoff') {
                    return $this->errorResponse(
                        'Only a playoff match needs a team to go through. Cancel this match instead.',
                        code: Response::HTTP_UNPROCESSABLE_ENTITY,
                    );
                }

                $isNewResult = $this->matchLifecycleManager->submitQuickResult(
                    $match,
                    'W/O',
                    (int) $request->input('winner_side'),
                    $request->user()->id,
                    isWalkover: true,
                );
            } elseif ($hasManualScores) {
                $validated = $request->validate([
                    'team_a_score' => ['required', 'integer', 'min:0', 'max:99'],
                    'team_b_score' => ['required', 'integer', 'min:0', 'max:99'],
                ]);

                $scoreA = (int) $validated['team_a_score'];
                $scoreB = (int) $validated['team_b_score'];

                if ($scoreA === $scoreB) {
                    return $this->errorResponse(
                        'Scores cannot be tied. Enter the final winning score.',
                        code: Response::HTTP_UNPROCESSABLE_ENTITY,
                    );
                }

                $isNewResult = $this->matchLifecycleManager->submitQuickResult(
                    $match,
                    "{$scoreA}-{$scoreB}",
                    $scoreA > $scoreB ? 0 : 1,
                    $request->user()->id,
                );
            } elseif ($match->status === MatchLifecycleStatus::Completed && ! $request->has('winner_side')) {
                // The host pressed "Record result" twice: the first one counted.
                $isNewResult = false;
            } elseif ($match->status === MatchLifecycleStatus::AwaitingConfirmation && $match->winner_side !== null) {
                // Host confirming & recording the score submitted by the assigned Live Scorer.
                $score = $request->filled('score') ? (string) $request->input('score') : $match->score;
                $winnerSide = $request->has('winner_side')
                    ? (int) $request->input('winner_side')
                    : (int) $match->winner_side;

                $isNewResult = $this->matchLifecycleManager->submitQuickResult(
                    $match,
                    $score,
                    $winnerSide,
                    $request->user()->id,
                );
            } else {
                // Try live scoring submission first
                $submitted = false;

                if ($match->match_id !== null) {
                    $submitted = $this->matchLifecycleManager->submitScore($match, $request->user()->id);
                }

                if (! $submitted) {
                    // Fall back to quick result: score is optional, winner_side is required
                    $request->validate([
                        'score' => 'nullable|string',
                        'winner_side' => 'required|integer|in:0,1',
                    ]);

                    $isNewResult = $this->matchLifecycleManager->submitQuickResult(
                        $match,
                        $request->input('score'),
                        (int) $request->input('winner_side'),
                        $request->user()->id,
                    );
                }
            }

            // Run post-match processing (updates leaderboard, stats, releases court)
            $result = $this->postMatchProcessor->process($match->fresh(), $request->user()->id);

            return $this->successResponse(
                data: [
                    'score_finalized' => $result->scoreFinalized,
                    'winner_side' => $result->winnerSide,
                    'stats_updated' => $result->statsUpdated,
                    'court_released' => $result->courtReleased,
                    'queue_updated' => $result->queueUpdated,
                    'next_matches_generated' => $result->nextMatchesGenerated,
                    'errors' => $result->problems(),
                ],
                message: $isNewResult ? 'Match result recorded.' : 'This result was already recorded.',
            );
        } catch (ResultConflictException $e) {
            return $this->exceptionResponse($e, Response::HTTP_CONFLICT);
        } catch (RuntimeException $e) {
            return $this->exceptionResponse($e, Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    public function correctMatch(
        Request $request,
        OpenPlaySession $session,
        OpenPlayMatch $match,
    ): JsonResponse {
        Gate::authorize('manage', $session);

        $validated = $request->validate(['reason' => ['nullable', 'string', 'max:255']]);
        [$score, $winnerSide] = $this->submittedResult($request);

        try {
            $changed = $this->matchResultCorrector->correct(
                $match,
                $score,
                $winnerSide,
                $request->user()->id,
                $validated['reason'] ?? null,
            );
        } catch (ResultConflictException $e) {
            return $this->exceptionResponse($e, Response::HTTP_CONFLICT);
        }

        // Saving the same result again finishes a bracket step that failed earlier.
        $problems = $changed
            ? []
            : $this->postMatchProcessor->process($match->fresh(), $request->user()->id)->problems();

        return $this->successResponse(
            data: ['changed' => $changed, 'errors' => $problems],
            message: $changed ? 'Result corrected.' : 'This result was already recorded.',
        );
    }

    /**
     * A player or the scorer says the recorded result is wrong.
     */
    public function requestMatchCorrection(
        Request $request,
        OpenPlaySession $session,
        OpenPlayMatch $match,
    ): JsonResponse {
        Gate::authorize('reportResult', [$session, $match]);

        [$score, $winnerSide] = $this->submittedResult($request);

        try {
            $this->matchResultCorrector->requestCorrection($match, $score, $winnerSide, $request->user()->id);
        } catch (ResultConflictException $e) {
            return $this->exceptionResponse($e, Response::HTTP_CONFLICT);
        }

        return $this->successResponse(
            message: 'Sent to the host. The recorded result stays until they check it.',
            code: Response::HTTP_CREATED,
        );
    }

    /**
     * The host accepts or turns down a score that disagrees with the result.
     */
    public function reviewMatchSubmission(
        Request $request,
        OpenPlaySession $session,
        OpenPlayMatch $match,
        MatchResultSubmission $submission,
    ): JsonResponse {
        Gate::authorize('manage', $session);

        $approve = $request->validate([
            'decision' => ['required', 'in:approve,reject'],
        ])['decision'] === 'approve';

        try {
            $this->matchResultCorrector->review($submission, $approve, $request->user()->id);
        } catch (ResultConflictException $e) {
            return $this->exceptionResponse($e, Response::HTTP_CONFLICT);
        }

        return $this->successResponse(
            message: $approve ? 'Result changed to the submitted score.' : 'The recorded result stays.',
        );
    }

    /**
     * Read a result sent as two scores, or as a winner with an optional score
     * text for matches with several games.
     *
     * @return array{0: string|null, 1: int}
     *
     * @throws ValidationException
     */
    private function submittedResult(Request $request): array
    {
        $validated = $request->validate([
            'team_a_score' => ['required_without:winner_side', 'required_with:team_b_score', 'integer', 'min:0', 'max:99'],
            'team_b_score' => ['required_without:winner_side', 'required_with:team_a_score', 'integer', 'min:0', 'max:99'],
            'winner_side' => ['required_without:team_a_score', 'integer', 'in:0,1'],
            'score' => ['nullable', 'string', 'max:64'],
        ]);

        if (isset($validated['team_a_score'], $validated['team_b_score'])) {
            $scoreA = (int) $validated['team_a_score'];
            $scoreB = (int) $validated['team_b_score'];

            if ($scoreA === $scoreB) {
                throw ValidationException::withMessages([
                    'team_b_score' => 'Scores cannot be tied. Enter the final winning score.',
                ]);
            }

            return ["{$scoreA}-{$scoreB}", $scoreA > $scoreB ? 0 : 1];
        }

        $score = $validated['score'] ?? null;
        $winnerSide = (int) $validated['winner_side'];

        preg_match_all('/(\d+)\s*-\s*(\d+)/', (string) $score, $games, PREG_SET_ORDER);
        $lead = collect($games)->sum(fn (array $game): int => (int) $game[1] <=> (int) $game[2]);

        if ($lead !== 0 && ($lead > 0 ? 0 : 1) !== $winnerSide) {
            throw ValidationException::withMessages([
                'winner_side' => "The winner doesn't match the score. Check both and try again.",
            ]);
        }

        return [$score, $winnerSide];
    }

    public function cancelMatch(
        Request $request,
        OpenPlaySession $session,
        OpenPlayMatch $match,
    ): JsonResponse {
        Gate::authorize('manage', $session);
        if ((int) $match->open_play_session_id !== (int) $session->id) {
            return $this->errorResponse("That match isn't part of this session. Refresh and try again.", code: Response::HTTP_NOT_FOUND);
        }

        $reason = $request->input('reason', 'Cancelled by organizer');

        try {
            $this->matchLifecycleManager->voidMatch($match, $reason, $request->user()->id);
            $this->autoPlanner->plan($session->fresh());

            return $this->successResponse(message: 'Match cancelled.');
        } catch (ResultConflictException $e) {
            return $this->exceptionResponse($e, Response::HTTP_CONFLICT);
        } catch (RuntimeException $e) {
            return $this->exceptionResponse($e, Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    // â”€â”€â”€ Public Live View â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€

    public function publicLive(Request $request, string $slug): JsonResponse
    {
        $session = OpenPlaySession::query()
            ->where('slug', $slug)
            ->firstOrFail();

        $viewerId = $this->resolveViewer($request)?->id;
        $token = $request->query('token');
        $canWatch = $this->shareService->canAccess($session, is_string($token) ? $token : null)
            || EventVisibility::isInSession($session, $viewerId);

        // Drafts and sessions the venue hasn't approved aren't published yet.
        if (! $canWatch || ! Contract::canViewOpenPlay($session, $viewerId, is_string($token) ? $token : null)) {
            return $this->errorResponse('Session not found.', code: Response::HTTP_NOT_FOUND);
        }

        return $this->successResponse(
            data: $this->publicBoardView->build($session),
        );
    }

    public function shareInfo(Request $request, OpenPlaySession $session): JsonResponse
    {
        Gate::authorize('manage', $session);

        return $this->successResponse(
            data: $this->shareService->qrPayload($session),
        );
    }

    // ─── Session CRUD (v2) ──────────────────────────────────────────────────────

    /**
     * List sessions with scope/level/search filters (mirrors the legacy contract
     * the SPA consumes: an array, newest-first within the scope).
     */
    public function index(Request $request): JsonResponse
    {
        $viewer = $this->resolveViewer($request);
        $viewerId = $viewer?->id;
        $scope = (string) $request->query('scope', 'upcoming');

        if (! in_array($scope, SessionDiscovery::SCOPES, true)) {
            return $this->fieldError('scope', 'Choose upcoming, joined, hosted or past.');
        }

        $only = $request->validate([
            ...EventFilters::rules(),
            'level' => ['nullable', Rule::in(SessionDiscovery::LEVELS)],
            'format' => ['nullable', Rule::in(SessionDiscovery::FORMATS)],
            'play_mode' => ['nullable', 'in:singles,doubles'],
        ], [
            ...EventFilters::messages(),
            'level.*' => 'Choose a skill level.',
            'format.*' => 'Choose a format.',
            'play_mode.*' => 'Choose singles or doubles.',
        ]);

        // Explicit X-Tenant-ID scoping (numeric id or slug).
        $tenantHeader = $request->header('X-Tenant-ID');
        $tenantId = null;

        if ($tenantHeader !== null && $tenantHeader !== '') {
            $tenantId = is_numeric($tenantHeader)
                ? (int) $tenantHeader
                : Tenant::query()->where('slug', $tenantHeader)->value('id');

            if ($tenantId === null) {
                return $this->errorResponse(
                    message: "We couldn't find that venue.",
                    code: Response::HTTP_NOT_FOUND,
                );
            }
        }

        $filters = EventFilters::from($request);
        $query = $this->discovery->query($scope, $viewerId, $filters, $only, $tenantId === null ? null : (int) $tenantId)
            ->with([
                'court', 'courts', 'host', 'tenant.venueProfile', 'tenant.subscription', 'externalVenue', 'organizerClub',
                'participants.user.playerProfile', 'cohosts.playerProfile', 'feePayments.refunds', 'groups',
            ]);

        // Without a page the whole list comes back, as older apps expect it.
        $page = $filters->isPaged ? $query->paginate($filters->perPage, page: $filters->page) : null;
        $sessions = $page?->getCollection() ?? $query->limit(self::UNPAGED_LIMIT)->get();

        $memo = new SessionListMemo;

        return $this->successResponse(
            data: $sessions->map(fn (OpenPlaySession $session): array => EventCard::session($session, $viewerId, $filters, $memo))->values()->all(),
            meta: $page === null ? null : EventCard::pageMeta($page),
        );
    }

    /**
     * Session detail. Drafts and pending_approval/rejected sessions stay hidden
     * from anyone who is not a manager or a member (legacy parity).
     */
    public function show(Request $request, OpenPlaySession $session): JsonResponse
    {
        $viewer = $this->resolveViewer($request);
        $viewerId = $viewer?->id;

        $session->load([
            'court', 'courts', 'host', 'tenant.venueProfile', 'tenant.subscription',
            'organizerClub', 'participants.user.playerProfile',
        ]);

        $token = $this->shareToken($request);

        if (! Contract::canViewOpenPlay($session, $viewerId, $token)) {
            return $this->errorResponse(message: 'Session not found.', code: Response::HTTP_NOT_FOUND);
        }

        EventVisibility::rememberLink($session, $viewerId, $token);

        return $this->successResponse(data: Contract::openPlayDetail($session, $viewerId));
    }

    public function store(StoreOpenPlaySessionRequest $request): JsonResponse
    {
        return $this->transaction(fn (): JsonResponse => $this->createSession($request));
    }

    private function createSession(StoreOpenPlaySessionRequest $request): JsonResponse
    {
        $resolved = $this->resolveSessionPayload($request, null);

        if (isset($resolved['error'])) {
            return $resolved['error'];
        }

        $resolved['courts'] ??= $this->eventVenues->saveCourts($resolved['external']['courts']);

        $session = OpenPlaySession::create([
            'tenant_id' => $resolved['venue']?->id,
            'venue_mode' => $resolved['external'] === null ? 'registered' : 'external',
            'court_id' => $resolved['courts'][0]->id,
            'organizer_type' => $resolved['type'],
            'organizer_id' => $resolved['organizer_id'],
            'host_id' => $request->user()->id,
            'title' => trim((string) $request->input('title')),
            'description' => trim((string) $request->input('description', '')),
            'rules' => $this->textOrNull($request->input('rules')),
            'cancellation_policy' => $this->textOrNull($request->input('cancellation_policy')),
            'min_participants' => $request->input('min_participants'),
            'queue_config' => $this->queueConfig($request, null),
            'session_type' => (string) $request->input('session_type', 'open_play'),
            'skill_level' => (string) $request->input('skill_level', 'all'),
            'starts_at' => $resolved['starts_utc'],
            'ends_at' => $resolved['ends_utc'],
            'registration_deadline' => $resolved['deadline_utc'],
            'max_participants' => $resolved['capacity'],
            'fee' => $resolved['fee'],
            'member_fee' => $resolved['member_fee'],
            'members_only' => $resolved['members_only'],
            'court_fee' => $this->courtFeeFor($resolved['type'], $resolved['courts'], $resolved['starts'], $resolved['ends'], (int) $request->user()->id),
            'status' => $resolved['status'],
            'team_mode' => $request->input('team_mode', 'ad_hoc'),
            'play_mode' => $request->input('play_mode', 'doubles'),
            'is_ranked' => $request->boolean('is_ranked'),
            'dupr_enabled' => $request->boolean('dupr_enabled'),
            'rounds_planned' => $request->input('rounds_planned'),
            'automation_mode' => $request->input('automation_mode', 'full_auto'),
            'match_format' => $request->input('match_format', 'fair_queue'),
            'min_qualifying_games' => $request->input('min_qualifying_games'),
            'max_qualifying_games' => $request->input('max_qualifying_games'),
            'max_consecutive_games' => $request->input('max_consecutive_games'),
            'min_rest_minutes' => (int) ($request->input('min_rest_minutes') ?? 0),
            'playoff_config' => $request->input('playoff_config'),
            'settings' => JoinRules::merge(null, $request->input('join_rules')),
        ]);

        $session->courts()->sync($resolved['courts']->pluck('id')->all());
        $this->settleCourts($session, $resolved);

        // Anyone can already open the session's page, so its live board starts
        // public too. Members-only sessions start private.
        EventVisibility::choose($session, (string) $request->input('visibility', 'public'));
        $this->shareService->liveUrl($session);

        $this->auditLog->log(
            'open_play.session.created',
            $session,
            (int) $session->tenant_id,
            $request->user(),
            null,
            ['title' => $session->title, 'status' => (string) $session->getRawOriginal('status')],
        );

        $this->coHosts->add($session, (array) $request->input('co_host_ids', []), $request->user());
        $this->saveFirstGroups($request, $session, $resolved['courts']);

        return $this->successResponse(
            data: Contract::openPlayDetail($session->fresh(), (int) $request->user()->id),
            code: Response::HTTP_CREATED,
        );
    }

    /**
     * Groups chosen while creating. The form names each group's courts by their place in
     * the list it sent, because an outside place's courts have no ids until now.
     *
     * @param  Collection<int, Court>  $courts
     */
    private function saveFirstGroups(Request $request, OpenPlaySession $session, Collection $courts): void
    {
        $setup = $request->input('group_setup');

        if (! is_array($setup) || ($setup['groups'] ?? []) === []) {
            return;
        }

        $ids = $session->isExternal()
            ? $courts->modelKeys()
            : array_values(array_map('intval', (array) $request->input('court_ids')));
        $setup['groups'] = array_map(fn (array $group): array => [
            ...$group,
            'court_ids' => array_map(fn ($place): int => $ids[(int) $place] ?? 0, array_values($group['courts'] ?? [])),
        ], $setup['groups']);

        $this->skillGroups->save($session, $setup, $request->user());
    }

    /**
     * The points a game goes to live with the queue's other settings.
     *
     * @param  array<string, mixed>|null  $config
     * @return array<string, mixed>|null
     */
    private function queueConfig(Request $request, ?array $config): ?array
    {
        $scoring = array_filter([
            'target' => $request->input('target_score'),
            'win_by' => $request->input('win_by'),
        ]);

        // These two can be cleared, so an empty one counts when the form sent it.
        foreach (['score_cap' => 'cap', 'time_limit_minutes' => 'time_limit_minutes'] as $field => $key) {
            if ($request->has($field)) {
                $scoring[$key] = (int) $request->input($field);
            }
        }

        return $scoring === []
            ? $config
            : [...($config ?? []), 'scoring' => array_filter([...($config['scoring'] ?? []), ...array_map('intval', $scoring)])];
    }

    private function textOrNull(mixed $value): ?string
    {
        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }

    public function update(UpdateOpenPlaySessionRequest $request, OpenPlaySession $session): JsonResponse
    {
        Gate::authorize('update', $session);

        // One the venue turned down can be sent again with another time or court.
        if ($session->status->isTerminal() && $session->getRawOriginal('status') !== 'rejected') {
            return $this->errorResponse(
                message: 'This session has already finished, so it cannot be changed.',
                code: Response::HTTP_CONFLICT,
            );
        }

        return DB::transaction(fn (): JsonResponse => $this->saveSession($request, $session));
    }

    private function saveSession(UpdateOpenPlaySessionRequest $request, OpenPlaySession $session): JsonResponse
    {
        $resolved = $this->resolveSessionPayload($request, $session);

        if (isset($resolved['error'])) {
            return $resolved['error'];
        }

        $isRanked = $request->has('is_ranked') && $request->input('is_ranked') !== null
            ? $request->boolean('is_ranked')
            : (bool) $session->is_ranked;

        // Every result in a session has to count the same way.
        if ($isRanked !== (bool) $session->is_ranked
            && $session->matches()->where('status', MatchLifecycleStatus::Completed->value)->exists()) {
            return $this->fieldError(
                'is_ranked',
                "This session already has results, so whether it counts toward rankings can't change.",
            );
        }

        $isDuprRated = $isRanked && ($request->input('dupr_enabled') !== null
            ? $request->boolean('dupr_enabled')
            : (bool) $session->dupr_enabled);

        // Lines, matches and standings are already built on singles or doubles.
        foreach (['play_mode' => 'doubles', 'team_mode' => 'ad_hoc'] as $field => $usual) {
            if ($session->status->isActive() && $request->filled($field)
                && $request->input($field) !== ($session->{$field} ?? $usual) && $session->matches()->exists()) {
                return $this->fieldError($field, "Singles, doubles and partners can't change once matches have been made.");
            }
        }

        $resolved['courts'] ??= $this->eventVenues->saveCourts($resolved['external']['courts'], $session);

        $busyCourt = $session->courtAllocations()
            ->whereNotIn('court_id', $resolved['courts']->pluck('id'))
            ->whereNotNull('current_match_id')
            ->with('court:id,name')
            ->first();

        if ($busyCourt !== null) {
            return $this->fieldError('court_ids', "{$busyCourt->court?->name} has a match on it. Finish or move that match before you take the court out.");
        }

        $old = [
            'title' => $session->title,
            'starts_at' => $session->starts_at?->toIso8601String(),
            'max_participants' => $session->max_participants,
            'fee' => (string) $session->fee,
        ];

        $session->update([
            'tenant_id' => $resolved['venue']?->id,
            'venue_mode' => $resolved['external'] === null ? 'registered' : 'external',
            'court_id' => $resolved['courts'][0]->id,
            'organizer_type' => $resolved['type'],
            'organizer_id' => $resolved['organizer_id'],
            'title' => trim((string) $request->input('title', $session->title)),
            'description' => trim((string) $request->input('description', (string) $session->description)),
            'rules' => $request->has('rules') ? $this->textOrNull($request->input('rules')) : $session->rules,
            'cancellation_policy' => $request->has('cancellation_policy') ? $this->textOrNull($request->input('cancellation_policy')) : $session->cancellation_policy,
            'min_participants' => $request->has('min_participants') ? $request->input('min_participants') : $session->min_participants,
            'queue_config' => $this->queueConfig($request, $session->queue_config),
            'session_type' => (string) $request->input('session_type', (string) $session->session_type),
            'skill_level' => (string) $request->input('skill_level', (string) $session->skill_level),
            'starts_at' => $resolved['starts_utc'],
            'ends_at' => $resolved['ends_utc'],
            'registration_deadline' => $resolved['deadline_utc'],
            'max_participants' => $resolved['capacity'],
            'fee' => $resolved['fee'],
            'member_fee' => $resolved['member_fee'],
            'members_only' => $resolved['members_only'],
            'court_fee' => $this->courtFeeFor($resolved['type'], $resolved['courts'], $resolved['starts'], $resolved['ends'], (int) $session->host_id),
            'team_mode' => $request->filled('team_mode') ? $request->input('team_mode') : $session->team_mode,
            'play_mode' => $request->filled('play_mode') ? $request->input('play_mode') : $session->play_mode,
            'is_ranked' => $isRanked,
            'dupr_enabled' => $isDuprRated,
            'rounds_planned' => $request->filled('rounds_planned') ? $request->input('rounds_planned') : $session->rounds_planned,
            'automation_mode' => $request->filled('automation_mode') ? $request->input('automation_mode') : $session->automation_mode,
            'automation_paused' => $request->has('automation_paused') ? (bool) $request->boolean('automation_paused') : $session->automation_paused,
            'match_format' => $request->filled('match_format') ? $request->input('match_format') : $session->match_format,
            'min_qualifying_games' => $request->has('min_qualifying_games') ? $request->input('min_qualifying_games') : $session->min_qualifying_games,
            'max_qualifying_games' => $request->has('max_qualifying_games') ? $request->input('max_qualifying_games') : $session->max_qualifying_games,
            'max_consecutive_games' => $request->has('max_consecutive_games') ? $request->input('max_consecutive_games') : $session->max_consecutive_games,
            'min_rest_minutes' => $request->has('min_rest_minutes') ? (int) ($request->input('min_rest_minutes') ?? 0) : (int) ($session->min_rest_minutes ?? 0),
            'playoff_config' => $request->has('playoff_config') ? $request->input('playoff_config') : $session->playoff_config,
            'settings' => JoinRules::merge($session->settings, $request->input('join_rules')),
        ]);

        if ($request->filled('visibility') && $request->input('visibility') !== EventVisibility::access($session)) {
            EventVisibility::choose($session, (string) $request->input('visibility'));
        }

        $session->courts()->sync($resolved['courts']->pluck('id')->all());
        // A court taken off the session stops getting its matches.
        $session->courtAllocations()->whereNotIn('court_id', $resolved['courts']->pluck('id'))->delete();
        $this->settleCourts($session, $resolved);
        $this->umpires->endForRemovedCourts(
            $session,
            $resolved['courts']->pluck('id')->map(fn ($id): int => (int) $id)->all(),
            (int) $request->user()->id,
        );

        $this->auditLog->log(
            'open_play.session.updated',
            $session,
            (int) $session->tenant_id,
            $request->user(),
            $old,
            ['title' => $session->title, 'starts_at' => $session->starts_at?->toIso8601String()],
        );

        // More room means the next people waiting get a spot.
        if ((int) $session->max_participants > (int) $old['max_participants']) {
            $this->registrations->moveUp($session);
        }

        return $this->successResponse(
            data: Contract::openPlayDetail($session->fresh(), (int) $request->user()->id),
        );
    }

    /**
     * Delete an upcoming session with no money on record. Sessions that are
     * running, finished, or have payments must be cancelled instead so the
     * ledger stays intact (legacy parity).
     */
    public function destroy(Request $request, OpenPlaySession $session): JsonResponse
    {
        $user = $request->user();

        if (! Contract::setsUpOpenPlay($session, (int) $user->id)) {
            return $this->errorResponse(
                message: "Only the session's organizers can delete it.",
                code: Response::HTTP_FORBIDDEN,
            );
        }

        $status = Contract::openPlayStatus($session);

        if ($status === 'live') {
            return $this->errorResponse(
                message: 'This session is running. Cancel it instead so players see why it stopped.',
                code: Response::HTTP_CONFLICT,
            );
        }

        if ($status === 'completed') {
            return $this->errorResponse(
                message: 'Completed sessions stay on record.',
                code: Response::HTTP_CONFLICT,
            );
        }

        $payments = OpenPlayFeePayment::query()->where('open_play_session_id', $session->id)->count()
            + OpenPlayFeeRefund::query()
                ->whereIn('open_play_fee_payment_id', OpenPlayFeePayment::query()
                    ->where('open_play_session_id', $session->id)
                    ->pluck('id'))
                ->count();

        if ($payments > 0) {
            return $this->errorResponse(
                message: 'This session has money on record. Cancel it instead so the payments stay with the players.',
                code: Response::HTTP_CONFLICT,
            );
        }

        DB::transaction(function () use ($session): void {
            OpenPlayFeeRefund::query()
                ->whereIn('open_play_fee_payment_id', OpenPlayFeePayment::query()
                    ->where('open_play_session_id', $session->id)
                    ->pluck('id'))
                ->delete();
            OpenPlayFeePayment::query()->where('open_play_session_id', $session->id)->delete();
            DB::table('open_play_queue_games')->where('open_play_session_id', $session->id)->delete();
            DB::table('open_play_session_courts')->where('open_play_session_id', $session->id)->delete();
            DB::table('open_play_participants')->where('open_play_session_id', $session->id)->delete();
            $session->delete();
        });

        $this->covers->discard($session->cover_path);
        $this->auditLog->log('open_play.session.deleted', $session, (int) $session->tenant_id, $user);

        return $this->successResponse(data: ['deleted' => true], message: 'Session deleted.');
    }

    /**
     * Cancel a session with a player-visible reason.
     */
    public function cancel(Request $request, OpenPlaySession $session): JsonResponse
    {
        $user = $request->user();

        if (! Contract::setsUpOpenPlay($session, (int) $user->id)) {
            return $this->errorResponse(
                message: "Only the session's organizers can cancel it.",
                code: Response::HTTP_FORBIDDEN,
            );
        }

        $reason = trim((string) $request->input('reason', ''));

        if ($reason === '') {
            return $this->fieldError('reason', 'Add a reason. Registered players see it.');
        }

        if ($session->status->isTerminal() || $session->status === SessionStatus::Completing) {
            return $this->errorResponse(
                message: 'Only upcoming sessions can be cancelled.',
                code: Response::HTTP_CONFLICT,
            );
        }

        try {
            // Saved with the new status, so the notice to players carries it.
            $session->status_reason = $reason;
            $this->sessionManager->cancel($session, $user->id, $reason);
        } catch (InvalidArgumentException|RuntimeException $e) {
            return $this->exceptionResponse($e, Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $this->auditLog->log(
            'open_play.session.cancelled',
            $session,
            (int) $session->tenant_id,
            $user,
            null,
            ['reason' => $reason],
        );

        return $this->successResponse(
            data: Contract::openPlayDetail($session->fresh(), (int) $user->id),
            message: 'Session cancelled.',
        );
    }

    /**
     * Move a session through its v2 lifecycle stages:
     * publish → open_registration → open_check_in → mark_ready.
     */
    public function lifecycle(Request $request, OpenPlaySession $session): JsonResponse
    {
        Gate::authorize('publish', $session);

        $action = (string) $request->input('action');

        if (! in_array($action, ['publish', 'open_registration', 'open_check_in', 'mark_ready'], true)) {
            return $this->fieldError('action', 'Choose what to do next with this session.');
        }

        try {
            if ($action === 'publish' && ($refusal = $this->publishSession($session, (int) $request->user()->id)) !== null) {
                return $refusal;
            }

            match ($action) {
                'publish' => null,
                'open_registration' => $this->sessionManager->openRegistration($session, $request->user()->id),
                'open_check_in' => $this->sessionManager->openCheckIn($session, $request->user()->id),
                'mark_ready' => $this->sessionManager->markReady($session, $request->user()->id),
            };
        } catch (InvalidArgumentException|RuntimeException $e) {
            return $this->exceptionResponse($e, Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $this->auditLog->log(
            "open_play.session.{$action}",
            $session,
            (int) $session->tenant_id,
            $request->user(),
            null,
            ['status' => $session->fresh()->status->value],
        );

        return $this->successResponse(
            data: ['status' => $session->fresh()->status->value],
            message: 'Session updated.',
        );
    }

    // ─── Player registration (v2) ───────────────────────────────────────────────

    /**
     * Self-registration for the signed-in player. When the session is full the
     * player is placed on the waitlist instead of being rejected.
     */
    public function register(Request $request, OpenPlaySession $session): JsonResponse
    {
        $user = $request->user();

        if (! $user->isPlayerOnly()) {
            return $this->errorResponse(
                message: 'Only players can join open play sessions.',
                code: Response::HTTP_FORBIDDEN,
            );
        }

        $viewerId = (int) $user->id;

        if (! EventVisibility::canOpen($session, $viewerId)) {
            return $this->errorResponse(message: 'Session not found.', code: Response::HTTP_NOT_FOUND);
        }

        if (Contract::canManageOpenPlay($session, $viewerId)) {
            return $this->errorResponse(
                message: "You're running this session, so players register for it from their own account.",
                code: Response::HTTP_FORBIDDEN,
            );
        }

        if ($session->court_request_status === 'pending') {
            return $this->errorResponse(
                message: 'Waiting for the venue to approve the courts. Registration opens after that.',
                code: Response::HTTP_CONFLICT,
            );
        }

        if (! $session->status->acceptsRegistrations()) {
            return $this->errorResponse(
                message: "This session isn't open for registration.",
                code: Response::HTTP_CONFLICT,
            );
        }

        $deadline = $session->registration_deadline ?? $session->starts_at;

        if ($deadline !== null && now()->greaterThan($deadline)) {
            return $this->errorResponse(
                message: 'Registration for this session has closed.',
                code: Response::HTTP_CONFLICT,
            );
        }

        if ($this->courtBookings->isMissingCourts($session)) {
            return $this->errorResponse(
                message: "The host is still arranging the courts, so this session can't take players right now.",
                code: Response::HTTP_CONFLICT,
            );
        }

        $member = $this->isSessionMember($session, $viewerId);
        $organizerName = Contract::openPlaySession($session, $viewerId)['organizer']['name'] ?? 'the organizer';

        if ($session->organizer_type === 'community' && DB::table('club_members')
            ->where('club_id', $session->organizer_id)
            ->where('user_id', $viewerId)
            ->where('status', 'suspended')
            ->exists()) {
            return $this->errorResponse(
                message: "Your membership with {$organizerName} is suspended.",
                code: Response::HTTP_FORBIDDEN,
            );
        }

        if ($session->members_only && ! $member) {
            return $this->errorResponse(
                message: "This session is for {$organizerName} members. Join the club first.",
                code: Response::HTTP_FORBIDDEN,
            );
        }

        $existing = $session->participants()
            ->where('user_id', $viewerId)
            ->where('status', '!=', 'cancelled')
            ->first();

        if ($existing !== null) {
            return $this->errorResponse(message: Registrations::alreadyThere($existing), code: Response::HTTP_CONFLICT);
        }

        $preferredGroup = $request->filled('preferred_group_id') ? (int) $request->input('preferred_group_id') : null;

        if ($problem = $this->registrations->joinProblem($session, $this->registrations->candidate($user, $preferredGroup))) {
            return $this->fieldError(...$problem);
        }

        try {
            $participant = $this->participantManager->register($session, $user, $member, preferredGroupId: $preferredGroup);
        } catch (RuntimeException $e) {
            return $this->exceptionResponse($e, Response::HTTP_CONFLICT);
        }

        $this->auditLog->log('open_play.registration.created', $participant, (int) $session->tenant_id, $user);

        $fresh = $participant->fresh();

        return $this->successResponse(
            data: Contract::openPlayDetail($session->fresh(), $viewerId),
            message: match ($fresh?->status) {
                'waitlisted' => "You're on the waitlist (number {$fresh->waitlist_position}).",
                'requested' => "Request sent. You'll hear back when the host answers.",
                default => 'Registered.',
            },
            code: Response::HTTP_CREATED,
        );
    }

    /**
     * The signed-in player leaves the session; the waitlist auto-promotes with
     * a capacity re-check.
     */
    public function withdraw(Request $request, OpenPlaySession $session): JsonResponse
    {
        $user = $request->user();
        $viewerId = (int) $user->id;

        $mine = $session->participants()
            ->where('user_id', $viewerId)
            ->whereIn('status', ['registered', 'waitlisted', 'requested', 'checked_in'])
            ->first();

        if ($mine === null) {
            return $this->errorResponse(
                message: "You're not registered for this session.",
                code: Response::HTTP_NOT_FOUND,
            );
        }

        $state = $mine->participant_state;

        if (! $state instanceof ParticipantState) {
            $state = ParticipantState::tryFrom((string) ($mine->getRawOriginal('participant_state') ?? ''))
                ?? ParticipantState::Registered;
        }

        if (! in_array($state, [ParticipantState::Requested, ParticipantState::Registered, ParticipantState::Waitlisted], true)) {
            return $this->errorResponse(
                message: "You've already checked in. Ask the host if you need to leave.",
                code: Response::HTTP_CONFLICT,
            );
        }

        if ($mine->status === 'registered') {
            $hours = (int) (Contract::settings($session->tenant?->venueProfile)['open_play_cancellation_hours'] ?? 12);
            $start = $session->starts_at;

            if ($start !== null && now()->greaterThan($start->copy()->subHours($hours))) {
                return $this->errorResponse(
                    message: "Cancellations closed {$hours} hours before the start. Message the host.",
                    code: Response::HTTP_CONFLICT,
                );
            }
        }

        $this->registrations->leave($session, $mine, $user);

        $this->auditLog->log('open_play.registration.withdrawn', $mine, (int) $session->tenant_id, $user);

        return $this->successResponse(
            data: Contract::openPlayDetail($session->fresh(), $viewerId),
            message: "You've left this session.",
        );
    }

    // ─── Fixed-partner teams (v2) ───────────────────────────────────────────────

    public function teamsIndex(Request $request, OpenPlaySession $session): JsonResponse
    {
        $viewer = $this->resolveViewer($request);
        $viewerId = $viewer?->id;

        $session->load(['teams.members.participant.user.playerProfile']);

        if (! Contract::canViewOpenPlay($session, $viewerId, $this->shareToken($request))) {
            return $this->errorResponse(message: 'Session not found.', code: Response::HTTP_NOT_FOUND);
        }

        $seated = $session->participants()->whereIn('status', OpenPlayParticipant::SEATED)->pluck('id')->map(fn ($id): int => (int) $id);
        $playing = array_map(fn (array $pair): string => implode('-', $pair), FixedPairs::among($session, $seated));
        $isManager = $viewerId !== null && Contract::canManageOpenPlay($session, $viewerId);

        return $this->successResponse(
            data: $session->teams
                // The bracket shows the teams made for it.
                ->reject(fn (OpenPlayTeam $team): bool => (bool) $team->is_playoff_team)
                ->map(fn (OpenPlayTeam $team): array => $this->teamPayload($team, $viewerId, $isManager) + [
                    // False when a partner left, so the other one needs a new partner.
                    'complete' => in_array($team->members->pluck('open_play_participant_id')->map(fn ($id): int => (int) $id)->sort()->implode('-'), $playing, true),
                ])
                ->values()
                ->all(),
        );
    }

    /**
     * Register a fixed-partner team (two registered participants) before the
     * session starts.
     */
    public function storeTeam(Request $request, OpenPlaySession $session): JsonResponse
    {
        Gate::authorize('manage', $session);

        if (! FixedPairs::applies($session)) {
            return $this->fieldError('team_mode', "This session doesn't use fixed partner teams.");
        }

        $request->validate([
            'participant_ids' => ['required', 'array', 'size:2', 'distinct'],
            'participant_ids.*' => ['integer'],
            'name' => ['nullable', 'string', 'max:120'],
            'seed' => ['nullable', 'integer', 'min:1'],
        ]);

        $participantIds = array_map('intval', $request->input('participant_ids'));

        $response = $this->transaction(function () use ($request, $session, $participantIds): JsonResponse {
            // Two hosts pairing at once can't use the same player twice.
            $locked = OpenPlaySession::query()->lockForUpdate()->findOrFail($session->id);

            if ($locked->status->isTerminal()) {
                return $this->errorResponse('This session has already finished.', code: Response::HTTP_CONFLICT);
            }

            $participants = $locked->participants()
                ->whereIn('id', $participantIds)
                ->whereIn('status', ['registered', 'checked_in'])
                ->get();

            if ($participants->count() !== 2 || count(array_unique($participantIds)) !== 2) {
                return $this->fieldError('participant_ids', 'Both players need to be registered for this session first.');
            }

            if (array_diff($participantIds, FixedPairs::withoutPartner($locked)->pluck('id')->all()) !== []) {
                return $this->fieldError('participant_ids', 'One of the players is already on a team for this session.');
            }

            if (! SkillGroups::allowsMixing($locked) && $locked->groups()->exists()
                && $participants->pluck('open_play_group_id')->unique()->count() > 1) {
                return $this->fieldError('participant_ids', 'These players are in different groups, so they would never play together. Move one of them first.');
            }

            $seated = $locked->participants()->whereIn('status', ['registered', 'checked_in'])->pluck('id')->map(fn ($id): int => (int) $id);

            if ($locked->max_participants !== null
                && (count(FixedPairs::among($locked, $seated)) + 1) * 2 > (int) $locked->max_participants) {
                return $this->errorResponse(
                    message: "This session doesn't have room for another team.",
                    code: Response::HTTP_CONFLICT,
                );
            }

            $name = trim((string) $request->input('name', '')) ?: null;

            if ($name !== null && $locked->teams()->where('name', $name)->exists()) {
                return $this->fieldError('name', 'A team with that name already exists.');
            }

            $team = FixedPairs::make($locked, $participantIds[0], $participantIds[1], $name, $request->filled('seed') ? $request->integer('seed') : null);
            $locked->increment('queue_version');
            $this->auditLog->log('open_play.team.created', $team, (int) $locked->tenant_id, $request->user(), null, ['name' => $team->name]);

            return $this->successResponse(
                data: $this->teamPayload($team->fresh(['members.participant.user.playerProfile']), $request->user()->id, true),
                message: 'Team created.',
                code: Response::HTTP_CREATED,
            );
        });

        if ($response->isSuccessful()) {
            $this->playNewPairs($session->fresh(), $request->user()->id);
        }

        return $response;
    }

    /**
     * Give everyone without a partner one, in one go. Pairs already made stay as they are.
     */
    public function pairRest(Request $request, OpenPlaySession $session): JsonResponse
    {
        Gate::authorize('manage', $session);

        if (! FixedPairs::applies($session)) {
            return $this->fieldError('team_mode', "This session doesn't use fixed partner teams.");
        }

        $response = $this->transaction(function () use ($request, $session): JsonResponse {
            $locked = OpenPlaySession::query()->lockForUpdate()->findOrFail($session->id);

            if ($locked->status->isTerminal()) {
                return $this->errorResponse('This session has already finished.', code: Response::HTTP_CONFLICT);
            }

            $made = FixedPairs::pairRest($locked);

            if ($made->isNotEmpty()) {
                $locked->increment('queue_version');
                $this->auditLog->log('open_play.teams.paired', $locked, (int) $locked->tenant_id, $request->user(), null, ['teams' => $made->pluck('name')->all()]);
            }

            return $this->successResponse(
                data: ['made' => $made->count(), 'left' => FixedPairs::withoutPartner($locked)->count()],
                message: $made->isEmpty() ? 'Nobody could be paired.' : 'Players paired.',
            );
        });

        if ($response->isSuccessful()) {
            $this->playNewPairs($session->fresh(), $request->user()->id);
        }

        return $response;
    }

    /** A pair made during play gets a match, or completes the bracket that waited for it. */
    private function playNewPairs(OpenPlaySession $session, int $actorId): void
    {
        if (! $session->status->acceptsMatchmaking()) {
            return;
        }

        try {
            app(AutoBracket::class)->startStraight($session, $actorId);
            $this->autoPlanner->plan($session->fresh());
        } catch (Throwable $e) {
            Log::warning('New pairs could not be matched yet', ['session_id' => $session->id, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Remove a team. Only allowed before the session starts.
     */
    public function destroyTeam(Request $request, OpenPlaySession $session, OpenPlayTeam $team): JsonResponse
    {
        Gate::authorize('manage', $session);

        if ((int) $team->open_play_session_id !== (int) $session->id) {
            return $this->errorResponse(message: 'Team not found.', code: Response::HTTP_NOT_FOUND);
        }

        if ($session->status->isActive() || $session->status->isTerminal()) {
            return $this->errorResponse(
                message: "Teams can't change once the session starts.",
                code: Response::HTTP_CONFLICT,
            );
        }

        DB::transaction(function () use ($team): void {
            $team->members()->delete();
            $team->delete();
        });

        $this->auditLog->log('open_play.team.deleted', $team, (int) $session->tenant_id, $request->user());

        return $this->successResponse(data: ['deleted' => true], message: 'Team removed.');
    }

    // ─── Shared private helpers ─────────────────────────────────────────────────

    /**
     * Resolve the signed-in user from either the session guard (SPA cookie)
     * or the Sanctum bearer token, without requiring auth middleware.
     *
     * The bearer token is resolved from the request itself (not the cached
     * sanctum guard) so a public route can never see a previous request's
     * identity.
     */
    private function resolveViewer(Request $request): ?User
    {
        if ($user = $request->user()) {
            return $user instanceof User ? $user : null;
        }

        $token = $request->bearerToken();

        if ($token === null || $token === '') {
            return null;
        }

        $accessToken = PersonalAccessToken::findToken($token);
        $user = $accessToken?->tokenable;

        return $user instanceof User ? $user : null;
    }

    private function shareToken(Request $request): ?string
    {
        $token = $request->query('token');

        return is_string($token) ? $token : null;
    }

    private function isSessionMember(OpenPlaySession $session, int $userId): bool
    {
        if ($session->organizer_type === 'community') {
            return DB::table('club_members')
                ->where('club_id', $session->organizer_id)
                ->where('user_id', $userId)
                ->where('status', 'active')
                ->exists();
        }

        return DB::table('tenant_users')
            ->where('tenant_id', $session->tenant_id)
            ->where('user_id', $userId)
            ->where('status', 'active')
            ->exists();
    }

    private function teamPayload(OpenPlayTeam $team, ?int $viewerId, bool $isManager): array
    {
        return [
            'id' => (string) $team->id,
            'name' => (string) $team->name,
            'seed' => $team->seed,
            'status' => (string) $team->status,
            'members' => $team->members->map(function (OpenPlayTeamMember $member) use ($viewerId, $isManager): array {
                $participant = $member->participant;
                $userId = $participant?->user_id;
                $card = PublicPlayer::card($participant?->user, $isManager || ($userId !== null && (int) $userId === $viewerId));

                return [
                    'participant_id' => (string) $member->open_play_participant_id,
                    'user_id' => $userId !== null ? (string) $userId : null,
                    'name' => $card['name'],
                    'player' => ['id' => $participant?->playerKey() ?? ''] + $card,
                    'status' => (string) ($participant?->status ?? 'cancelled'),
                ];
            })->values()->all(),
        ];
    }

    /**
     * Court fee charged to community/personal organizers for using venue courts.
     * Venue-hosted sessions carry no court fee.
     */
    private function courtFeeFor(string $type, $courts, Carbon $starts, Carbon $ends, int $hostId): string
    {
        if (! in_array($type, ['community', 'personal'], true)) {
            return '0.00';
        }

        if (method_exists($courts, 'loadMissing')) {
            $courts->loadMissing('priceRules');
        }

        $minutes = (int) round(($ends->getTimestamp() - $starts->getTimestamp()) / 60);
        $total = 0.0;

        foreach ($courts as $court) {
            // The host already paid for this court through a booking.
            if ($this->availability->isBookedBy($hostId, $court, $starts, $ends)) {
                continue;
            }

            $court->loadMissing('priceRules');
            [, $lineTotal] = PlayerBookingView::lines($court, $starts->toImmutable(), $minutes);
            $total += (float) $lineTotal;
        }

        return number_format($total, 2, '.', '');
    }

    /**
     * Resolve and authorize the create/edit payload (mirrors the legacy
     * organizer, venue, court and timing rules).
     *
     * @return array<string, mixed>
     */
    private function resolveSessionPayload(Request $request, ?OpenPlaySession $existing): array
    {
        $viewerId = (int) $request->user()->id;
        $type = (string) $request->input('organizer_type', $existing?->organizer_type ?? 'venue');
        $organizerId = (int) $request->input('organizer_id', $existing?->organizer_id ?? 0);

        if ($type === 'personal') {
            $organizerId = $viewerId;
        }

        // Choosing a CourtFlex venue is enough; older apps don't name the mode.
        $isExternal = (string) $request->input(
            'venue_mode',
            $request->filled('venue_id') ? 'registered' : ($existing?->venue_mode ?? 'registered'),
        ) === 'external';
        $external = null;

        if ($existing !== null && $existing->status->isActive() && $isExternal !== $existing->isExternal()) {
            return ['error' => $this->fieldError('venue_mode', "The session is running, so it can't move to another place.")];
        }

        if ($isExternal) {
            if ($type === 'venue') {
                return ['error' => $this->fieldError('venue_mode', "A venue's own sessions are played on its own courts.")];
            }

            $external = $existing?->isExternal() && ! $request->has('external_venue') && ! $request->has('external_courts')
                ? $this->savedPlace($existing)
                : $this->eventVenues->read($request);

            if (isset($external['errors'])) {
                return ['error' => $this->errorResponse(
                    message: 'The given data was invalid.',
                    errors: $external['errors'],
                    code: Response::HTTP_UNPROCESSABLE_ENTITY,
                )];
            }
        }

        $venue = $isExternal ? null : Tenant::query()->with(['venueProfile'])
            ->find((int) $request->input('venue_id', $existing?->tenant_id ?? 0));

        if ($venue === null && ! $isExternal) {
            return ['error' => $this->fieldError('venue_id', 'Choose a venue.')];
        }

        if ($type === 'venue') {
            $canHostVenue = DB::table('tenant_users')
                ->join('roles', 'roles.id', '=', 'tenant_users.role_id')
                ->where('tenant_users.tenant_id', $venue->id)
                ->where('tenant_users.user_id', $viewerId)
                ->where('tenant_users.status', 'active')
                ->whereIn('roles.name', ['owner', 'staff'])
                ->exists();

            if (! $canHostVenue) {
                return ['error' => $this->errorResponse(
                    message: "Only the venue's owner or staff can host sessions for it.",
                    code: Response::HTTP_FORBIDDEN,
                )];
            }
        } elseif ($type === 'community') {
            $club = Club::query()->find($organizerId);

            if ($club === null) {
                return ['error' => $this->fieldError('organizer_id', 'Choose a club to host as.')];
            }

            $manages = (int) $club->creator_id === $viewerId
                || DB::table('club_members')
                    ->where('club_id', $club->id)
                    ->where('user_id', $viewerId)
                    ->whereIn('role', ['owner', 'admin'])
                    ->where('status', 'active')
                    ->exists();

            if (! $manages) {
                return ['error' => $this->errorResponse(
                    message: "Only the club's admins can host sessions for it.",
                    code: Response::HTTP_FORBIDDEN,
                )];
            }
        } else {
            $isTheirs = $existing?->organizer_type === 'personal' && (int) $existing->host_id === $viewerId;

            if (! $isTheirs && ($refusal = $this->hosting->personalRefusal($request->user())) !== null) {
                return ['error' => $this->errorResponse(message: $refusal, code: Response::HTTP_FORBIDDEN)];
            }

            if ($this->hosting->isPlayerHost($type, $request->user()) && ($refusal = $this->playerHostRefusal($request, $isExternal)) !== null) {
                return ['error' => $refusal];
            }
        }

        if ($type === 'venue' && $venue->id !== $organizerId) {
            return ['error' => $this->fieldError('venue_id', "A venue's own sessions are played on its own courts.")];
        }

        $settings = Contract::settings($venue?->venueProfile);

        if ($venue !== null && Contract::club($venue)['status'] !== 'active') {
            return ['error' => $this->fieldError('venue_id', "{$venue->name} isn't taking bookings right now.")];
        }

        if ($venue !== null && $type !== 'venue' && ! ($settings['allow_player_open_play'] ?? true)) {
            return ['error' => $this->fieldError('venue_id', "{$venue->name} doesn't host outside sessions. Choose another venue.")];
        }

        $timezone = (string) ($venue?->venueProfile?->timezone ?: 'Asia/Manila');

        try {
            $starts = $request->filled('starts_at')
                ? Carbon::parse((string) $request->input('starts_at'))
                : $existing?->starts_at?->copy();
            $ends = $request->filled('ends_at')
                ? Carbon::parse((string) $request->input('ends_at'))
                : $existing?->ends_at?->copy();

            if ($starts === null || $ends === null) {
                throw new RuntimeException('Missing session time.');
            }

            $starts->setTimezone($timezone);
            $ends->setTimezone($timezone);
        } catch (Throwable) {
            return ['error' => $this->fieldError('starts_at', 'Choose when the session starts.')];
        }

        $minutes = (int) round(($ends->getTimestamp() - $starts->getTimestamp()) / 60);

        if ($minutes < 60 || $minutes > 360) {
            return ['error' => $this->fieldError('ends_at', 'Sessions run between 1 and 6 hours.')];
        }

        $wasRejected = $existing?->getRawOriginal('status') === 'rejected';

        if (($existing === null || $wasRejected) && $starts->isPast()) {
            return ['error' => $this->fieldError('starts_at', 'That time has already passed.')];
        }

        try {
            if ($request->filled('registration_deadline')) {
                $deadline = Carbon::parse((string) $request->input('registration_deadline'))->setTimezone($timezone);
            } elseif ($existing?->registration_deadline !== null) {
                // Sign-ups keep closing the same time before the start when only the start moves.
                $deadline = $existing->registration_deadline->copy()
                    ->addSeconds($existing->starts_at === null ? 0 : $starts->getTimestamp() - $existing->starts_at->getTimestamp())
                    ->setTimezone($timezone);
            } else {
                $deadline = $starts->copy();
            }
        } catch (Throwable) {
            return ['error' => $this->fieldError('registration_deadline', 'Registration has to close at or before the start time.')];
        }

        if ($deadline->greaterThan($starts)) {
            return ['error' => $this->fieldError('registration_deadline', 'Registration has to close at or before the start time.')];
        }

        $fee = (string) $request->input('fee', (string) ($existing?->fee ?? '0'));
        $memberFee = (string) $request->input('member_fee', (string) ($existing?->member_fee ?? '0'));

        // A lower price is for members too, unless the host gives them their own.
        if (! $request->has('member_fee') && (float) $memberFee > (float) $fee) {
            $memberFee = $fee;
        }

        if ((float) $memberFee > (float) $fee) {
            return ['error' => $this->fieldError('member_fee', "Members can't pay more than everyone else.")];
        }

        $capacity = (int) $request->input('capacity', $existing?->max_participants ?? 0);

        if ((int) $request->input('min_participants', $existing?->min_participants ?? 0) > $capacity) {
            return ['error' => $this->fieldError('min_participants', "The fewest players can't be more than the most players.")];
        }

        if ($existing !== null) {
            // A spot held for someone on the waitlist counts too.
            $activeCount = $this->registrations->takenSpots($existing);

            if ($capacity < $activeCount) {
                return ['error' => $this->fieldError(
                    'capacity',
                    "{$activeCount} players are already registered. Capacity can't go below that.",
                )];
            }
        }

        $courtIds = array_map('intval', (array) $request->input(
            'court_ids',
            $existing !== null ? $existing->courts()->pluck('courts.id')->all() : [],
        ));
        // The rows stay locked until the session is saved, so a booking made at
        // the same moment can't take the same court.
        $courts = $venue === null ? null : Court::query()
            ->where('tenant_id', $venue->id)
            ->whereIn('id', $courtIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        if ($courts !== null && ($courts->isEmpty() || $courts->count() !== count(array_unique($courtIds)))) {
            return ['error' => $this->fieldError('court_ids', 'Choose courts at this venue.')];
        }

        $hostId = (int) ($existing?->host_id ?? $viewerId);
        $keepsItsSlot = $courts === null
            || ($existing !== null && ! $wasRejected && $this->keepsItsSlot($existing, $courts->modelKeys(), $starts, $ends));

        if ($existing !== null && ($busy = $this->courtInPlay(
            $existing,
            $courts?->modelKeys() ?? array_filter(array_column($external['courts'], 'id')),
        )) !== null) {
            return ['error' => $this->fieldError(
                $courts === null ? 'external_courts' : 'court_ids',
                "{$busy} has a match on it. Finish the match before taking the court off.",
            )];
        }

        // A draft holds no courts. They're checked when it's published.
        $isDraft = ($existing === null ? $request->input('status') : $existing->getRawOriginal('status')) === 'draft';

        foreach ($keepsItsSlot || $isDraft ? [] : $courts as $court) {
            if (! $this->availability->isAvailable(
                $court,
                $starts->toDateTimeString(),
                $ends->toDateTimeString(),
                null,
                $timezone,
                $existing?->id,
                $hostId,
            )) {
                return ['error' => $this->fieldError('court_ids', "{$court->name} is already taken at that time.")];
            }
        }

        // A session keeps the courts it has until it moves to another court or time.
        $isOutside = OrganizerCourtBookings::isOutsideHost($type);
        $isMoved = ! $isExternal
            && (! $keepsItsSlot || $isOutside !== OrganizerCourtBookings::isOutsideHost($existing?->organizer_type));
        $role = $this->hosting->roleAt($viewerId, $venue?->id);
        $mustSettle = $isMoved && $isOutside && $role !== 'owner';

        // Someone else's session would go back to waiting, or change under its players.
        if ($isMoved && $existing !== null && ! $isOutside && in_array($role, ['frontdesk', 'scorer'], true)
            && ($existing->status->isActive() || (int) $existing->host_id !== $viewerId)) {
            return ['error' => $this->errorResponse(
                message: 'Only the owner or a manager can change the time or courts of this session.',
                code: Response::HTTP_FORBIDDEN,
            )];
        }

        if ($mustSettle && ! $isDraft && $this->hosting->isPlayerHost($type, $request->user())
            && $this->courtBookings->refusal($hostId, $courts, $starts, $ends, 'this session') !== null
            && $this->hosting->hasTooManyWaiting($request->user(), $existing?->id)) {
            return ['error' => $this->errorResponse($this->tooManyWaitingMessage(), code: Response::HTTP_CONFLICT)];
        }

        // People are playing, so a running session can't go back to waiting.
        if ($mustSettle && $existing !== null && $existing->status->isActive()
            && ($refusal = $this->courtBookings->refusal($hostId, $courts, $starts, $ends, 'this session')) !== null) {
            return ['error' => $this->fieldError('court_ids', "The session is running. {$refusal}")];
        }

        if ($existing !== null
            && ($existing->organizer_type !== $type || (int) $existing->organizer_id !== $organizerId)
            && $existing->feePayments()->exists()) {
            return ['error' => $this->fieldError('organizer_id', "Players already paid the current host, so the host can't change.")];
        }

        $status = $existing !== null
            ? (string) $existing->getRawOriginal('status')
            : (string) $request->input('status', 'published');

        if ($existing === null && ! $isExternal && $type !== 'venue' && $role !== 'owner' && $status === 'published'
            && ($settings['require_open_play_approval'] ?? false)) {
            $status = 'pending_approval';
        }

        return [
            'type' => $type,
            'courts_by' => match (true) {
                ! $isMoved => 'kept',
                $mustSettle => 'outside host',
                // A manager can move a running session; nobody waits while people play.
                $role === 'owner' || $existing?->status->isActive() => 'owner',
                default => 'staff',
            },
            'external' => $external,
            'organizer_id' => $organizerId,
            'venue' => $venue,
            'courts' => $courts,
            'starts' => $starts,
            'ends' => $ends,
            'deadline' => $deadline,
            'starts_utc' => $starts->copy()->utc(),
            'ends_utc' => $ends->copy()->utc(),
            'deadline_utc' => $deadline->copy()->utc(),
            'capacity' => $capacity,
            'fee' => $fee,
            'member_fee' => $type === 'community' ? $memberFee : $fee,
            'members_only' => $type === 'community' && $request->boolean('members_only', (bool) $existing?->members_only),
            'status' => $status,
        ];
    }

    /**
     * Ties the session to where it is played: an outside place, the host's
     * booking, a request to the venue, or the venue's own courts.
     *
     * @param  array<string, mixed>  $resolved
     */
    private function settleCourts(OpenPlaySession $session, array $resolved): void
    {
        if ($resolved['external'] !== null) {
            $this->eventVenues->attach($session, $resolved['courts'], $resolved['external']['venue']);
            $this->courtBookings->unlink($session);
            $this->courtBookings->clearRequest($session);

            return;
        }

        $this->eventVenues->detach($session);

        match ($resolved['courts_by']) {
            'outside host' => $this->courtBookings->settle($session, $resolved['courts']),
            'staff' => $this->courtBookings->settleForStaff($session),
            'owner' => $this->courtBookings->settleByOwner($session),
            default => null,
        };

        // The courts are booked, but this venue also approves every outside session.
        if ($session->getRawOriginal('status') === 'pending_approval' && $session->court_request_status === null) {
            $this->courtBookings->tellVenue($session);
        }
    }

    /** What an ordinary player account can't do as a host. */
    private function playerHostRefusal(Request $request, bool $isExternal): ?JsonResponse
    {
        return match (true) {
            $isExternal => $this->fieldError('venue_mode', 'Choose a CourtFlex venue. Playing somewhere else needs an organizer account.'),
            $request->boolean('is_ranked') => $this->fieldError('is_ranked', 'Sessions hosted by players are casual. Ranked sessions need an organizer account.'),
            $request->boolean('dupr_enabled') => $this->fieldError('dupr_enabled', 'Sending results to DUPR needs an organizer account.'),
            default => null,
        };
    }

    private function tooManyWaitingMessage(): string
    {
        return 'You have '.HostingRules::MAX_WAITING.' sessions waiting for a venue. Wait for an answer or cancel one before you send another.';
    }

    /**
     * Editing a title or a fee keeps the place as it is.
     *
     * @return array{venue: array<string, mixed>, courts: list<array{id: int, name: string}>}
     */
    private function savedPlace(OpenPlaySession $session): array
    {
        return [
            'venue' => $session->externalVenue?->only([
                'name', 'address', 'barangay', 'city', 'province', 'country', 'latitude', 'longitude', 'map_url', 'instructions',
            ]) ?? [],
            'courts' => $session->courts()->orderBy('courts.id')->get()
                ->map(fn (Court $court): array => ['id' => (int) $court->id, 'name' => (string) $court->name])
                ->all(),
        ];
    }

    /**
     * The name of a court with a match on it that the edit would take away.
     *
     * @param  array<int, int|string>  $keeps
     */
    private function courtInPlay(OpenPlaySession $session, array $keeps): ?string
    {
        return $session->courtAllocations()
            ->whereNotNull('current_match_id')
            ->whereNotIn('court_id', array_map('intval', $keeps))
            ->with('court')
            ->first()?->court?->name;
    }

    /**
     * Editing a title or a fee must not fail because of the session's own time.
     *
     * @param  array<int, int>  $courtIds
     */
    private function keepsItsSlot(OpenPlaySession $session, array $courtIds, Carbon $starts, Carbon $ends): bool
    {
        $current = $session->courts()->pluck('courts.id')->map(fn ($id): int => (int) $id)->sort()->values()->all();
        $next = collect($courtIds)->map(fn ($id): int => (int) $id)->sort()->values()->all();

        return $current === $next
            && $session->starts_at?->getTimestamp() === $starts->getTimestamp()
            && $session->ends_at?->getTimestamp() === $ends->getTimestamp();
    }

    /**
     * Publish a draft once its courts are free and the venue has agreed.
     *
     * @return JsonResponse|null The refusal, or null when it was published.
     */
    private function publishSession(OpenPlaySession $session, int $actorId): ?JsonResponse
    {
        // Both read as a draft in the state machine, so check the stored value.
        if ($session->getRawOriginal('status') === 'pending_approval') {
            return $this->errorResponse('This session is waiting for the venue to approve it.', code: Response::HTTP_CONFLICT);
        }

        if ($this->courtBookings->isMissingCourts($session)) {
            return $this->errorResponse($this->courtBookings->missingMessage($session), code: Response::HTTP_CONFLICT);
        }

        return DB::transaction(function () use ($session, $actorId): ?JsonResponse {
            $taken = $session->status === SessionStatus::Draft && $session->starts_at !== null && $session->ends_at !== null
                ? $this->takenCourt($session)
                : null;

            if ($taken !== null) {
                return $this->errorResponse(
                    "{$taken->name} isn't available at that time. Choose another court or time before publishing.",
                    code: Response::HTTP_CONFLICT,
                );
            }

            $settings = Contract::settings($session->tenant?->venueProfile);
            $mustAsk = $session->status === SessionStatus::Draft && ! $session->isExternal()
                && $this->hosting->needsApproval($actorId, (int) $session->tenant_id);
            $isOutside = OrganizerCourtBookings::isOutsideHost($session->organizer_type);

            // No booking holds the courts, so the venue has to agree first.
            if ($mustAsk && ! ($isOutside && $this->courtBookings->holdsByBooking($session))) {
                if ($this->hosting->isPlayerHost($session->organizer_type, $session->host)
                    && $this->hosting->hasTooManyWaiting($session->host, $session->id)) {
                    return $this->errorResponse($this->tooManyWaitingMessage(), code: Response::HTTP_CONFLICT);
                }

                $this->courtBookings->ask($session);

                return $this->successResponse(
                    data: ['status' => 'pending_approval'],
                    message: 'Sent to the venue. Players can register once the venue approves the courts.',
                );
            }

            if ($mustAsk && ($settings['require_open_play_approval'] ?? false)) {
                $session->update(['status' => 'pending_approval']);
                $this->courtBookings->tellVenue($session);

                return $this->successResponse(
                    data: ['status' => 'pending_approval'],
                    message: 'Sent to the venue. It opens to players once the venue approves it.',
                );
            }

            $this->sessionManager->publish($session, $actorId);

            return null;
        });
    }

    /**
     * The first of the session's courts that something else is using.
     */
    private function takenCourt(OpenPlaySession $session): ?Court
    {
        $courts = Court::query()
            ->where(fn ($query) => $query
                ->whereKey($session->court_id)
                ->orWhereIn('id', $session->courts()->pluck('courts.id')))
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        if (! $session->isExternal()) {
            return $courts->first(fn (Court $court): bool => ! $this->availability->isAvailable(
                $court,
                $session->starts_at,
                $session->ends_at,
                null,
                (string) ($session->tenant?->venueProfile?->timezone ?: 'Asia/Manila'),
                $session->id,
                (int) $session->host_id,
            ));
        }

        return $courts->first(fn (Court $court): bool => $this->availability->isBlocked($court, $session->starts_at->copy()->utc(), $session->ends_at->copy()->utc())
            || $this->availability->hasConflictingEvent($court, $session->starts_at, $session->ends_at, $session->id)
            || $this->availability->hasConflictingBooking($court, $session->starts_at->copy()->utc(), $session->ends_at->copy()->utc(), null, (int) $session->host_id));
    }

    private function fieldError(string $field, string $message): JsonResponse
    {
        return $this->errorResponse(
            message: 'The given data was invalid.',
            errors: [$field => [$message]],
            code: Response::HTTP_UNPROCESSABLE_ENTITY,
        );
    }
}
