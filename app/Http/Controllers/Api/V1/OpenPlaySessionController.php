<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\MatchLifecycleStatus;
use App\Enums\ParticipantState;
use App\Enums\SessionStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\OpenPlay\StoreOpenPlaySessionRequest;
use App\Http\Requests\OpenPlay\UpdateOpenPlaySessionRequest;
use App\Http\Traits\ApiResponse;
use App\Models\Club;
use App\Models\Court;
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
use App\Services\OpenPlay\AutoPlanner;
use App\Services\OpenPlay\CourtAllocator;
use App\Services\OpenPlay\LeaderboardService;
use App\Services\OpenPlay\MatchLifecycleManager;
use App\Services\OpenPlay\MatchmakingEngine;
use App\Services\OpenPlay\ParticipantManager;
use App\Services\OpenPlay\PlayoffBracketEngine;
use App\Services\OpenPlay\PostMatchProcessor;
use App\Services\OpenPlay\QualificationService;
use App\Services\OpenPlay\QueueManager;
use App\Services\OpenPlay\SessionManager;
use App\Services\OpenPlay\ShareService;
use App\Support\Compat\Contract;
use App\Support\Compat\NotificationService;
use App\Support\Compat\PlayerBookingView;
use App\Support\OpenPlay\DashboardView;
use App\Support\OpenPlay\Matchup;
use App\Support\OpenPlay\PublicBoardView;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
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

    public function __construct(
        private readonly SessionManager $sessionManager,
        private readonly ParticipantManager $participantManager,
        private readonly MatchmakingEngine $matchmakingEngine,
        private readonly AutoPlanner $autoPlanner,
        private readonly MatchLifecycleManager $matchLifecycleManager,
        private readonly PostMatchProcessor $postMatchProcessor,
        private readonly CourtAllocator $courtAllocator,
        private readonly DashboardView $dashboardView,
        private readonly LeaderboardService $leaderboardService,
        private readonly PublicBoardView $publicBoardView,
        private readonly ShareService $shareService,
        private readonly AuditLogService $auditLog,
        private readonly BookingAvailabilityService $availability,
    ) {}

    // â”€â”€â”€ Session Lifecycle â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€

    public function start(Request $request, OpenPlaySession $session): JsonResponse
    {
        Gate::authorize('manage', $session);

        try {
            $this->sessionManager->start($session, $request->user()->id);
            $queued = $this->participantManager->activateCheckedInParticipants($session->fresh());

            $freshSession = $session->fresh();
            $playoffCfg = is_array($freshSession->playoff_config) ? $freshSession->playoff_config : [];
            $autoImmediatePlayoffs = ! empty($playoffCfg['enabled'])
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
            }

            $message = 'Session started.';

            if ($queued > 0) {
                $message .= ' '.$queued.' player(s) queued.';
            }

            if ($playoffGenerated) {
                $message .= ' Playoff bracket auto-generated with '.$planned->count().' match(es).';
            } elseif ($planned->isNotEmpty()) {
                $message .= ' '.$planned->count().' match(es) planned.';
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
            return $this->errorResponse($e->getMessage(), code: Response::HTTP_UNPROCESSABLE_ENTITY);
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
            return $this->errorResponse($e->getMessage(), code: Response::HTTP_UNPROCESSABLE_ENTITY);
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
            return $this->errorResponse($e->getMessage(), code: Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    public function complete(Request $request, OpenPlaySession $session): JsonResponse
    {
        Gate::authorize('manage', $session);

        try {
            $this->sessionManager->complete($session, $request->user()->id);

            return $this->successResponse(
                data: ['status' => $session->fresh()->status->value],
                message: 'Session completed.',
            );
        } catch (RuntimeException $e) {
            return $this->errorResponse($e->getMessage(), code: Response::HTTP_UNPROCESSABLE_ENTITY);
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
        Gate::authorize('view', $session);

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
        Gate::authorize('view', $session);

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
                'Session must be in progress to generate matchups (current: '.$session->status->value.').',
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
                    : 'Not enough waiting players to make a match.',
            );
        } catch (QueryException $e) {
            report($e);

            return $this->errorResponse(
                'The database is busy. Try again in a moment.',
                code: Response::HTTP_SERVICE_UNAVAILABLE,
            );
        } catch (Throwable $e) {
            report($e);

            return $this->errorResponse(
                $e->getMessage(),
                code: Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }
    }

    public function createManualMatch(Request $request, OpenPlaySession $session): JsonResponse
    {
        Gate::authorize('manage', $session);

        if (! $session->status->acceptsMatchmaking()) {
            return $this->errorResponse(
                'Session must be in progress to assign players (current: '.$session->status->value.').',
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

            $match = $this->matchmakingEngine->reserveMatchup($session, $matchup, $courtId);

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
                'The database is busy. Try again in a moment.',
                code: Response::HTTP_SERVICE_UNAVAILABLE,
            );
        } catch (Throwable $e) {
            report($e);

            return $this->errorResponse(
                $e->getMessage(),
                code: Response::HTTP_UNPROCESSABLE_ENTITY,
            );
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
            return $this->errorResponse('Participant does not belong to this session.', code: Response::HTTP_NOT_FOUND);
        }

        try {
            $this->participantManager->checkIn($participant, $request->user()->id);

            return $this->successResponse(
                data: Contract::openPlayDetail($session->fresh(), (int) $request->user()->id),
                message: 'Participant checked in.',
            );
        } catch (RuntimeException $e) {
            return $this->errorResponse($e->getMessage(), code: Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    public function moveUpParticipant(
        Request $request,
        OpenPlaySession $session,
        OpenPlayParticipant $participant,
    ): JsonResponse {
        Gate::authorize('manage', $session);
        if ((int) $participant->open_play_session_id !== (int) $session->id) {
            return $this->errorResponse('Participant does not belong to this session.', code: Response::HTTP_NOT_FOUND);
        }

        try {
            app(QueueManager::class)->moveUp($session, $participant);

            return $this->successResponse(message: 'Participant moved up in queue.');
        } catch (RuntimeException $e) {
            return $this->errorResponse($e->getMessage(), code: Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    public function restParticipant(
        Request $request,
        OpenPlaySession $session,
        OpenPlayParticipant $participant,
    ): JsonResponse {
        Gate::authorize('manage', $session);
        if ((int) $participant->open_play_session_id !== (int) $session->id) {
            return $this->errorResponse('Participant does not belong to this session.', code: Response::HTTP_NOT_FOUND);
        }

        try {
            $this->participantManager->rest($participant, $request->user()->id);

            return $this->successResponse(message: 'Participant set to resting.');
        } catch (RuntimeException $e) {
            return $this->errorResponse($e->getMessage(), code: Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    public function returnParticipant(
        Request $request,
        OpenPlaySession $session,
        OpenPlayParticipant $participant,
    ): JsonResponse {
        Gate::authorize('manage', $session);
        if ((int) $participant->open_play_session_id !== (int) $session->id) {
            return $this->errorResponse('Participant does not belong to this session.', code: Response::HTTP_NOT_FOUND);
        }

        try {
            $this->participantManager->returnFromRest($participant, $request->user()->id);

            return $this->successResponse(message: 'Participant returned to queue.');
        } catch (RuntimeException $e) {
            return $this->errorResponse($e->getMessage(), code: Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    public function withdrawParticipant(
        Request $request,
        OpenPlaySession $session,
        OpenPlayParticipant $participant,
    ): JsonResponse {
        Gate::authorize('manage', $session);
        if ((int) $participant->open_play_session_id !== (int) $session->id) {
            return $this->errorResponse('Participant does not belong to this session.', code: Response::HTTP_NOT_FOUND);
        }

        try {
            $this->participantManager->withdraw($participant, $request->user()->id);

            return $this->successResponse(message: 'Participant withdrawn.');
        } catch (RuntimeException $e) {
            return $this->errorResponse($e->getMessage(), code: Response::HTTP_UNPROCESSABLE_ENTITY);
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
            return $this->errorResponse('Match does not belong to this session.', code: Response::HTTP_NOT_FOUND);
        }

        try {
            // An upcoming match has no court yet, so give it a free one first.
            if ($this->courtAllocator->findByMatch($match) === null) {
                $this->courtAllocator->initializeCourts($session);

                if ($this->courtAllocator->availableCourtCount($session) === 0) {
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
            return $this->errorResponse($e->getMessage(), code: Response::HTTP_UNPROCESSABLE_ENTITY);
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
            return $this->errorResponse('Match does not belong to this session.', code: Response::HTTP_NOT_FOUND);
        }

        $request->validate(['court_id' => 'required|integer']);

        try {
            $allocation = $this->courtAllocator->findAllocation($session, (int) $request->input('court_id'));

            if ($allocation === null) {
                return $this->errorResponse('Court not found in this session.', code: Response::HTTP_NOT_FOUND);
            }

            $this->courtAllocator->assignCourt($allocation, $match);
            $this->autoPlanner->plan($session->fresh());

            return $this->successResponse(message: 'Court assigned.');
        } catch (RuntimeException $e) {
            return $this->errorResponse($e->getMessage(), code: Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    public function startMatch(
        Request $request,
        OpenPlaySession $session,
        OpenPlayMatch $match,
    ): JsonResponse {
        Gate::authorize('manage', $session);
        if ((int) $match->open_play_session_id !== (int) $session->id) {
            return $this->errorResponse('Match does not belong to this session.', code: Response::HTTP_NOT_FOUND);
        }

        try {
            // If starting an upcoming match that does not hold a court yet, assign a free court first.
            if ($this->courtAllocator->findByMatch($match) === null) {
                $this->courtAllocator->initializeCourts($session);
                if ($this->courtAllocator->availableCourtCount($session) === 0) {
                    return $this->errorResponse(
                        'No free court available. Finish an active match before starting this one.',
                        code: Response::HTTP_UNPROCESSABLE_ENTITY,
                    );
                }

                $allocation = $this->courtAllocator->reserveCourt(
                    $session,
                    $match->court_id !== null ? (int) $match->court_id : null,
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
                'The match could not start because the database is busy. Try again in a moment.',
                code: Response::HTTP_SERVICE_UNAVAILABLE,
            );
        } catch (RuntimeException $e) {
            return $this->errorResponse($e->getMessage(), code: Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    /**
     * Search active registered users eligible to be assigned as Live Scorer
     * (player, owner/club_owner, staff/club_staff, organizer, admin/sysadmin).
     */
    public function eligibleScorers(Request $request, OpenPlaySession $session): JsonResponse
    {
        Gate::authorize('manage', $session);

        $search = trim((string) $request->query('search', ''));
        $users = User::query()
            ->with(['tenantUsers.role:id,name', 'playerProfile:user_id'])
            ->where('account_status', 'active')
            ->when($search !== '', function ($query) use ($search): void {
                $query->where(function ($sub) use ($search): void {
                    $sub->where('name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%");
                });
            })
            ->orderBy('name')
            ->limit(60)
            ->get()
            ->filter(fn (User $u): bool => $this->isEligibleScorerUser($u))
            ->take(30)
            ->values();

        return $this->successResponse(
            data: $users->map(fn (User $u): array => [
                'id' => (string) $u->id,
                'name' => $u->name,
                'role_label' => $this->resolveScorerRoleLabel($u),
                'avatar_url' => $u->avatar_url ?? null,
            ])->values()->all(),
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
        ]);

        $mode = (string) $validated['scoring_mode'];
        $scorerUser = null;
        $scorerTag = null;

        if ($mode === 'live_scorer') {
            if (! empty($validated['scorer_user_id'])) {
                $scorerUser = $this->findEligibleScorer((int) $validated['scorer_user_id']);
                if ($scorerUser === null) {
                    return $this->errorResponse(
                        'Live Scorer must be an active registered user with role player, owner, staff, organizer, or admin.',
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

        $allocation->scoring_mode = $mode;
        $allocation->scorer_user_id = $mode === 'live_scorer' ? $scorerUser?->id : null;
        $allocation->scorer_tag = $mode === 'manual' ? $scorerTag : null;
        $allocation->save();

        // Also update the current match assigned to this court (and its linked GameMatch if live).
        $liveGameMatchId = null;
        $currentMatch = $allocation->currentMatch;
        if ($currentMatch === null) {
            $currentMatch = OpenPlayMatch::query()
                ->where('open_play_session_id', $session->id)
                ->where('court_id', $court->id)
                ->whereNotIn('status', [
                    MatchLifecycleStatus::Completed,
                    MatchLifecycleStatus::Cancelled,
                ])
                ->orderByRaw('CASE WHEN match_id IS NOT NULL THEN 0 ELSE 1 END')
                ->latest('id')
                ->first();
        }

        if ($currentMatch !== null) {
            $currentMatch->scoring_mode = $mode;
            $currentMatch->scorer_user_id = $allocation->scorer_user_id;
            $currentMatch->scorer_tag = $allocation->scorer_tag;
            $currentMatch->save();

            if ($mode === 'live_scorer' && $scorerUser !== null && $currentMatch->gameMatch !== null) {
                $currentMatch->gameMatch->scorer_id = $scorerUser->id;
                $currentMatch->gameMatch->save();
                $liveGameMatchId = $currentMatch->gameMatch->id;
            }
        }

        // Notify the assigned referee/umpire/scorer immediately so it appears in their notification bell.
        if ($mode === 'live_scorer' && $scorerUser !== null && (int) $scorerUser->id !== (int) $request->user()->id) {
            NotificationService::notify(
                (int) $scorerUser->id,
                'matches',
                'scorer_assigned',
                $liveGameMatchId !== null ? "Assigned to score {$court->name}" : "Assigned as referee/scorer for {$court->name}",
                $liveGameMatchId !== null
                    ? "{$request->user()->name} assigned you to score {$court->name} in {$session->title}. Tap to open Live Scorer."
                    : "{$request->user()->name} assigned you as referee/scorer for {$court->name} in {$session->title}. Tap to open the court scorer.",
                $liveGameMatchId !== null
                    ? "/matches/{$liveGameMatchId}?session={$session->id}"
                    : "/open-play/{$session->id}/courts/{$court->id}/score",
            );
        }

        return $this->successResponse(
            data: [
                'court_id' => (string) $court->id,
                'scoring_mode' => $allocation->scoring_mode,
                'scorer_tag' => $allocation->scorer_tag,
                'scorer' => $scorerUser !== null ? [
                    'id' => (string) $scorerUser->id,
                    'name' => $scorerUser->name,
                    'role_label' => $this->resolveScorerRoleLabel($scorerUser),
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
            return $this->errorResponse('Match does not belong to this session.', code: Response::HTTP_NOT_FOUND);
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
                $scorerUser = $this->findEligibleScorer((int) $validated['scorer_user_id']);
                if ($scorerUser === null) {
                    return $this->errorResponse(
                        'Live Scorer must be an active registered user with role player, owner, staff, organizer, or admin.',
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

        $liveGameMatchId = null;
        if ($mode === 'live_scorer' && $scorerUser !== null && $match->gameMatch !== null) {
            $match->gameMatch->scorer_id = $scorerUser->id;
            $match->gameMatch->save();
            $liveGameMatchId = $match->gameMatch->id;
        }

        if ($mode === 'live_scorer' && $scorerUser !== null && (int) $scorerUser->id !== (int) $request->user()->id) {
            $courtLink = $match->court_id !== null
                ? "/open-play/{$session->id}/courts/{$match->court_id}/score"
                : "/sessions/{$session->id}";

            NotificationService::notify(
                (int) $scorerUser->id,
                'matches',
                'scorer_assigned',
                $liveGameMatchId !== null ? 'Assigned as match scorer' : 'Assigned as match referee/scorer',
                $liveGameMatchId !== null
                    ? "{$request->user()->name} assigned you to score a match in {$session->title}. Tap to open Live Scorer."
                    : "{$request->user()->name} assigned you as referee/scorer for a match in {$session->title}. Tap to open the court scorer.",
                $liveGameMatchId !== null
                    ? "/matches/{$liveGameMatchId}?session={$session->id}"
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
                    'role_label' => $this->resolveScorerRoleLabel($scorerUser),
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

        $match = $allocation?->currentMatch;
        if ($match === null || $match->status === MatchLifecycleStatus::Completed || $match->status === MatchLifecycleStatus::Cancelled) {
            $match = OpenPlayMatch::query()
                ->with('gameMatch')
                ->where('open_play_session_id', $session->id)
                ->where('court_id', $court->id)
                ->whereNotIn('status', [
                    MatchLifecycleStatus::Completed,
                    MatchLifecycleStatus::Cancelled,
                ])
                ->orderByRaw('CASE WHEN match_id IS NOT NULL THEN 0 ELSE 1 END')
                ->latest('id')
                ->first();
        }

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
                'live_url' => $gameMatchId !== null ? "/matches/{$gameMatchId}?session={$session->id}" : null,
            ],
        );
    }

    private function findEligibleScorer(int $userId): ?User
    {
        $user = User::query()
            ->with(['tenantUsers.role:id,name', 'playerProfile:user_id'])
            ->where('id', $userId)
            ->where('account_status', 'active')
            ->first();

        if ($user === null || ! $this->isEligibleScorerUser($user)) {
            return null;
        }

        return $user;
    }

    private function isEligibleScorerUser(User $user): bool
    {
        if (! $user->isActive()) {
            return false;
        }

        if ($user->playerProfile !== null) {
            return true;
        }

        foreach (['player', 'owner', 'club_owner', 'staff', 'club_staff', 'organizer', 'admin', 'sysadmin'] as $role) {
            if ($user->hasRole($role)) {
                return true;
            }
        }

        return $user->tenantUsers->where('status', 'active')->isNotEmpty();
    }

    private function resolveScorerRoleLabel(User $user): string
    {
        if ($user->hasRole('sysadmin') || $user->hasRole('admin')) {
            return 'Admin';
        }
        if ($user->hasRole('organizer')) {
            return 'Organizer';
        }
        $tenantRoles = $user->tenantUsers
            ->where('status', 'active')
            ->map(fn ($m) => strtolower((string) ($m->role?->name ?? $m->staff_role ?? '')));
        if ($tenantRoles->contains('club_owner') || $tenantRoles->contains('owner')) {
            return 'Owner';
        }
        if ($tenantRoles->isNotEmpty()) {
            return 'Staff';
        }

        return 'Player';
    }

    public function scoreMatch(
        Request $request,
        OpenPlaySession $session,
        OpenPlayMatch $match,
    ): JsonResponse {
        Gate::authorize('score', $session);
        if ((int) $match->open_play_session_id !== (int) $session->id) {
            return $this->errorResponse('Match does not belong to this session.', code: Response::HTTP_NOT_FOUND);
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
            return $this->errorResponse($e->getMessage(), code: Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    public function completeMatch(
        Request $request,
        OpenPlaySession $session,
        OpenPlayMatch $match,
    ): JsonResponse {
        Gate::authorize('manage', $session);
        if ((int) $match->open_play_session_id !== (int) $session->id) {
            return $this->errorResponse('Match does not belong to this session.', code: Response::HTTP_NOT_FOUND);
        }

        try {
            $hasManualScores = $request->has('team_a_score') || $request->has('team_b_score');

            if ($hasManualScores) {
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

                $this->matchLifecycleManager->submitQuickResult(
                    $match,
                    "{$scoreA}-{$scoreB}",
                    $scoreA > $scoreB ? 0 : 1,
                    $request->user()->id,
                );
            } elseif ($match->status === MatchLifecycleStatus::AwaitingConfirmation && $match->winner_side !== null) {
                // Host confirming & recording the score submitted by the assigned Live Scorer.
                $score = $request->filled('score') ? (string) $request->input('score') : $match->score;
                $winnerSide = $request->has('winner_side')
                    ? (int) $request->input('winner_side')
                    : (int) $match->winner_side;

                $this->matchLifecycleManager->submitQuickResult(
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

                    $this->matchLifecycleManager->submitQuickResult(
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
                    'errors' => $result->errors,
                ],
                message: 'Match result recorded.',
            );
        } catch (RuntimeException $e) {
            return $this->errorResponse($e->getMessage(), code: Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    public function cancelMatch(
        Request $request,
        OpenPlaySession $session,
        OpenPlayMatch $match,
    ): JsonResponse {
        Gate::authorize('manage', $session);
        if ((int) $match->open_play_session_id !== (int) $session->id) {
            return $this->errorResponse('Match does not belong to this session.', code: Response::HTTP_NOT_FOUND);
        }

        $reason = $request->input('reason', 'Cancelled by organizer');

        try {
            $this->matchLifecycleManager->voidMatch($match, $reason, $request->user()->id);
            $this->autoPlanner->plan($session->fresh());

            return $this->successResponse(message: 'Match cancelled.');
        } catch (RuntimeException $e) {
            return $this->errorResponse($e->getMessage(), code: Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    // â”€â”€â”€ Public Live View â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€

    public function publicLive(Request $request, string $slug): JsonResponse
    {
        $session = OpenPlaySession::query()
            ->where('slug', $slug)
            ->firstOrFail();

        if (! $this->shareService->canAccess($session, $request->query('token'))) {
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

        if (! in_array($scope, ['upcoming', 'joined', 'hosted', 'past'], true)) {
            return $this->fieldError('scope', 'Choose upcoming, joined, hosted or past.');
        }

        $level = $request->query('level');

        if ($level !== null && ! in_array($level, ['all', 'beginner', 'novice', 'intermediate', 'advanced', 'pro'], true)) {
            return $this->fieldError('level', 'Choose a skill level.');
        }

        $search = mb_strtolower(trim((string) $request->query('search', '')));

        $query = OpenPlaySession::query()
            ->with(['court', 'courts', 'host', 'tenant.venueProfile', 'tenant.subscription', 'organizerClub', 'participants.user.playerProfile']);

        // Explicit X-Tenant-ID scoping (numeric id or slug).
        $tenantHeader = $request->header('X-Tenant-ID');

        if ($tenantHeader !== null && $tenantHeader !== '') {
            $tenantId = is_numeric($tenantHeader)
                ? (int) $tenantHeader
                : Tenant::query()->where('slug', $tenantHeader)->value('id');

            if ($tenantId === null) {
                return $this->errorResponse(
                    message: 'Requested tenant facility was not found.',
                    code: Response::HTTP_NOT_FOUND,
                );
            }

            $query->where('tenant_id', $tenantId);
        }

        // Unpublished drafts only ever surface in the hosted scope.
        if ($scope !== 'hosted') {
            $query->where('status', '!=', 'draft');
        }

        if ($scope === 'past') {
            $query->where('ends_at', '<=', now())
                ->where('ends_at', '>=', now()->subDays(90));
        } elseif ($scope === 'upcoming') {
            $query->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()));
        }

        // Pre-fetch managed club & tenant IDs in 2 queries to avoid N+1 authorization lookups in the filter loop.
        $managedClubIds = $viewerId !== null
            ? DB::table('club_members')
                ->where('user_id', $viewerId)
                ->whereIn('role', ['owner', 'admin', 'manager', 'organizer'])
                ->where('status', 'active')
                ->pluck('club_id')
                ->map(fn ($id): int => (int) $id)
                ->flip()
                ->all()
            : [];

        $managedTenantIds = $viewerId !== null
            ? DB::table('tenant_users')
                ->join('roles', 'roles.id', '=', 'tenant_users.role_id')
                ->where('tenant_users.user_id', $viewerId)
                ->where('tenant_users.status', 'active')
                ->whereIn('roles.name', ['owner', 'staff'])
                ->pluck('tenant_users.tenant_id')
                ->map(fn ($id): int => (int) $id)
                ->flip()
                ->all()
            : [];

        $sessions = $query->latest('created_at')->latest('id')->limit(500)->get()
            ->filter(function (OpenPlaySession $session) use ($viewerId, $scope, $managedClubIds, $managedTenantIds): bool {
                $status = Contract::openPlayStatus($session);
                $joined = $viewerId !== null && $session->participants
                    ->contains(fn ($p) => (int) $p->user_id === $viewerId && $p->status !== 'cancelled');
                $canManage = $viewerId !== null && (
                    (int) $session->host_id === $viewerId
                    || ($session->organizer_type === 'community' && isset($managedClubIds[(int) $session->organizer_id]))
                    || ($session->organizer_type === 'venue' && isset($managedTenantIds[(int) $session->tenant_id]))
                );
                $hosted = $canManage;

                return match ($scope) {
                    'joined' => $joined && $status !== 'completed' && $status !== 'rejected',
                    'hosted' => $hosted && $status !== 'completed',
                    'past' => $status === 'completed' && ($joined || $hosted),
                    default => in_array($status, ['published', 'live'], true),
                };
            })
            ->filter(fn (OpenPlaySession $session) => $level === null
                || $session->skill_level === $level
                || ! filled($session->skill_level)
                || $session->skill_level === 'all')
            ->filter(fn (OpenPlaySession $session) => $search === ''
                || str_contains(mb_strtolower((string) $session->title), $search)
                || str_contains(mb_strtolower((string) $session->tenant?->name), $search)
                || str_contains(mb_strtolower((string) $session->organizerClub?->name), $search)
                || str_contains(mb_strtolower((string) $session->host?->name), $search)
                || str_contains(mb_strtolower((string) $session->description), $search))
            ->sortByDesc(fn (OpenPlaySession $session): array => [
                $session->created_at?->getTimestamp() ?? 0,
                (int) $session->id,
            ])
            ->values();

        return $this->successResponse(
            data: $sessions->map(fn (OpenPlaySession $session) => Contract::openPlaySession($session, $viewerId))->all(),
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

        if (! $this->canViewSession($session, $viewerId)) {
            return $this->errorResponse(message: 'Session not found.', code: Response::HTTP_NOT_FOUND);
        }

        return $this->successResponse(data: Contract::openPlayDetail($session, $viewerId));
    }

    public function store(StoreOpenPlaySessionRequest $request): JsonResponse
    {
        $resolved = $this->resolveSessionPayload($request, null);

        if (isset($resolved['error'])) {
            return $resolved['error'];
        }

        $session = OpenPlaySession::create([
            'tenant_id' => $resolved['venue']->id,
            'court_id' => $resolved['courts'][0]->id,
            'organizer_type' => $resolved['type'],
            'organizer_id' => $resolved['organizer_id'],
            'host_id' => $request->user()->id,
            'title' => trim((string) $request->input('title')),
            'description' => trim((string) $request->input('description', '')),
            'session_type' => (string) $request->input('session_type', 'open_play'),
            'skill_level' => (string) $request->input('skill_level', 'all'),
            'starts_at' => $resolved['starts_utc'],
            'ends_at' => $resolved['ends_utc'],
            'registration_deadline' => $resolved['deadline_utc'],
            'max_participants' => $resolved['capacity'],
            'fee' => $resolved['fee'],
            'member_fee' => $resolved['member_fee'],
            'members_only' => $resolved['members_only'],
            'court_fee' => $this->courtFeeFor($resolved['type'], $resolved['courts'], $resolved['starts'], $resolved['ends']),
            'status' => $resolved['status'],
            'team_mode' => $request->input('team_mode', 'ad_hoc'),
            'play_mode' => $request->input('play_mode', 'doubles'),
            'rounds_planned' => $request->input('rounds_planned'),
            'automation_mode' => $request->input('automation_mode', 'full_auto'),
            'match_format' => $request->input('match_format', 'fair_queue'),
            'min_qualifying_games' => $request->input('min_qualifying_games'),
            'max_qualifying_games' => $request->input('max_qualifying_games'),
            'max_consecutive_games' => $request->input('max_consecutive_games'),
            'min_rest_minutes' => (int) ($request->input('min_rest_minutes') ?? 0),
            'playoff_config' => $request->input('playoff_config'),
        ]);

        $session->courts()->sync($resolved['courts']->pluck('id')->all());

        $this->auditLog->log(
            'open_play.session.created',
            $session,
            (int) $session->tenant_id,
            $request->user(),
            null,
            ['title' => $session->title, 'status' => (string) $session->getRawOriginal('status')],
        );

        return $this->successResponse(
            data: Contract::openPlayDetail($session->fresh(), (int) $request->user()->id),
            code: Response::HTTP_CREATED,
        );
    }

    public function update(UpdateOpenPlaySessionRequest $request, OpenPlaySession $session): JsonResponse
    {
        Gate::authorize('update', $session);

        if ($session->status->isTerminal()) {
            return $this->errorResponse(
                message: 'This session has already finished, so it cannot be changed.',
                code: Response::HTTP_CONFLICT,
            );
        }

        $resolved = $this->resolveSessionPayload($request, $session);

        if (isset($resolved['error'])) {
            return $resolved['error'];
        }

        $old = [
            'title' => $session->title,
            'starts_at' => $session->starts_at?->toIso8601String(),
            'max_participants' => $session->max_participants,
            'fee' => (string) $session->fee,
        ];

        $session->update([
            'tenant_id' => $resolved['venue']->id,
            'court_id' => $resolved['courts'][0]->id,
            'organizer_type' => $resolved['type'],
            'organizer_id' => $resolved['organizer_id'],
            'title' => trim((string) $request->input('title', $session->title)),
            'description' => trim((string) $request->input('description', (string) $session->description)),
            'session_type' => (string) $request->input('session_type', (string) $session->session_type),
            'skill_level' => (string) $request->input('skill_level', (string) $session->skill_level),
            'starts_at' => $resolved['starts_utc'],
            'ends_at' => $resolved['ends_utc'],
            'registration_deadline' => $resolved['deadline_utc'],
            'max_participants' => $resolved['capacity'],
            'fee' => $resolved['fee'],
            'member_fee' => $resolved['member_fee'],
            'members_only' => $resolved['members_only'],
            'court_fee' => $this->courtFeeFor($resolved['type'], $resolved['courts'], $resolved['starts'], $resolved['ends']),
            'team_mode' => $request->filled('team_mode') ? $request->input('team_mode') : $session->team_mode,
            'play_mode' => $request->filled('play_mode') ? $request->input('play_mode') : $session->play_mode,
            'rounds_planned' => $request->filled('rounds_planned') ? $request->input('rounds_planned') : $session->rounds_planned,
            'automation_mode' => $request->filled('automation_mode') ? $request->input('automation_mode') : $session->automation_mode,
            'automation_paused' => $request->has('automation_paused') ? (bool) $request->boolean('automation_paused') : $session->automation_paused,
            'match_format' => $request->filled('match_format') ? $request->input('match_format') : $session->match_format,
            'min_qualifying_games' => $request->has('min_qualifying_games') ? $request->input('min_qualifying_games') : $session->min_qualifying_games,
            'max_qualifying_games' => $request->has('max_qualifying_games') ? $request->input('max_qualifying_games') : $session->max_qualifying_games,
            'max_consecutive_games' => $request->has('max_consecutive_games') ? $request->input('max_consecutive_games') : $session->max_consecutive_games,
            'min_rest_minutes' => $request->has('min_rest_minutes') ? (int) ($request->input('min_rest_minutes') ?? 0) : (int) ($session->min_rest_minutes ?? 0),
            'playoff_config' => $request->has('playoff_config') ? $request->input('playoff_config') : $session->playoff_config,
        ]);

        $session->courts()->sync($resolved['courts']->pluck('id')->all());

        $this->auditLog->log(
            'open_play.session.updated',
            $session,
            (int) $session->tenant_id,
            $request->user(),
            $old,
            ['title' => $session->title, 'starts_at' => $session->starts_at?->toIso8601String()],
        );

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

        if (! Contract::canManageOpenPlay($session, (int) $user->id)) {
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

        $this->auditLog->log('open_play.session.deleted', $session, (int) $session->tenant_id, $user);

        return $this->successResponse(data: ['deleted' => true], message: 'Session deleted.');
    }

    /**
     * Cancel a session with a player-visible reason.
     */
    public function cancel(Request $request, OpenPlaySession $session): JsonResponse
    {
        $user = $request->user();

        if (! Contract::canManageOpenPlay($session, (int) $user->id)) {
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
            $this->sessionManager->cancel($session, $user->id, $reason);
            $session->forceFill(['status_reason' => $reason])->save();
        } catch (InvalidArgumentException|RuntimeException $e) {
            return $this->errorResponse($e->getMessage(), code: Response::HTTP_UNPROCESSABLE_ENTITY);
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
            return $this->fieldError('action', 'Choose publish, open_registration, open_check_in or mark_ready.');
        }

        try {
            match ($action) {
                'publish' => $this->sessionManager->publish($session, $request->user()->id),
                'open_registration' => $this->sessionManager->openRegistration($session, $request->user()->id),
                'open_check_in' => $this->sessionManager->openCheckIn($session, $request->user()->id),
                'mark_ready' => $this->sessionManager->markReady($session, $request->user()->id),
            };
        } catch (InvalidArgumentException|RuntimeException $e) {
            return $this->errorResponse($e->getMessage(), code: Response::HTTP_UNPROCESSABLE_ENTITY);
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

        if (Contract::canManageOpenPlay($session, $viewerId)) {
            return $this->errorResponse(
                message: "You're running this session, so players register for it from their own account.",
                code: Response::HTTP_FORBIDDEN,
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

        $member = $this->isSessionMember($session, $viewerId);
        $organizerName = Contract::openPlaySession($session, $viewerId)['organizer']['name'] ?? 'the organizer';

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
            return $this->errorResponse(
                message: $existing->status === 'waitlisted'
                    ? "You're already on the waitlist (number {$existing->waitlist_position})."
                    : "You're already registered for this session.",
                code: Response::HTTP_CONFLICT,
            );
        }

        try {
            $participant = $this->participantManager->register($session, $user, $member);
        } catch (RuntimeException $e) {
            return $this->errorResponse($e->getMessage(), code: Response::HTTP_CONFLICT);
        }

        $this->auditLog->log('open_play.registration.created', $participant, (int) $session->tenant_id, $user);

        $fresh = $participant->fresh();

        return $this->successResponse(
            data: Contract::openPlayDetail($session->fresh(), $viewerId),
            message: $fresh !== null && $fresh->status === 'waitlisted'
                ? "You're on the waitlist (number {$fresh->waitlist_position})."
                : 'Registered.',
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
            ->whereIn('status', ['registered', 'waitlisted', 'checked_in'])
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

        if (! in_array($state, [ParticipantState::Registered, ParticipantState::Waitlisted], true)) {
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

        DB::transaction(function () use ($mine, $session): void {
            $mine->update([
                'status' => 'cancelled',
                'participant_state' => ParticipantState::Withdrawn->value,
                'waitlist_position' => null,
                'queue_state' => null,
                'queue_position' => null,
                'queue_since' => null,
            ]);

            $this->participantManager->promoteFromWaitlist($session);
        });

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

        $session->load(['teams.members.participant.user']);

        if (! $this->canViewSession($session, $viewerId)) {
            return $this->errorResponse(message: 'Session not found.', code: Response::HTTP_NOT_FOUND);
        }

        return $this->successResponse(
            data: $session->teams->map(fn (OpenPlayTeam $team) => $this->teamPayload($team))->values()->all(),
        );
    }

    /**
     * Register a fixed-partner team (two registered participants) before the
     * session starts.
     */
    public function storeTeam(Request $request, OpenPlaySession $session): JsonResponse
    {
        Gate::authorize('manage', $session);

        if ($session->team_mode !== 'fixed_partners') {
            return $this->fieldError('team_mode', "This session doesn't use fixed partner teams.");
        }

        $request->validate([
            'participant_ids' => ['required', 'array', 'size:2', 'distinct'],
            'participant_ids.*' => ['integer'],
            'name' => ['nullable', 'string', 'max:120'],
            'seed' => ['nullable', 'integer', 'min:1'],
        ]);

        $participantIds = array_map('intval', $request->input('participant_ids'));

        $participants = $session->participants()
            ->whereIn('id', $participantIds)
            ->whereIn('status', ['registered', 'checked_in'])
            ->get();

        if ($participants->count() !== 2 || count(array_unique($participantIds)) !== 2) {
            return $this->fieldError('participant_ids', 'Both players must be registered participants of this session.');
        }

        $alreadyTeamed = OpenPlayTeamMember::query()
            ->whereIn('open_play_participant_id', $participantIds)
            ->whereHas('team', fn ($q) => $q->where('open_play_session_id', $session->id))
            ->exists();

        if ($alreadyTeamed) {
            return $this->fieldError('participant_ids', 'One of the players is already on a team for this session.');
        }

        $teamCount = $session->teams()->count();

        if ($session->max_participants !== null && ($teamCount + 1) * 2 > (int) $session->max_participants) {
            return $this->errorResponse(
                message: 'Adding this team would exceed the session capacity.',
                code: Response::HTTP_CONFLICT,
            );
        }

        $name = trim((string) $request->input('name', '')) ?: 'Team '.($teamCount + 1);

        if ($session->teams()->where('name', $name)->exists()) {
            return $this->fieldError('name', 'A team with that name already exists.');
        }

        $team = DB::transaction(function () use ($session, $request, $name, $participantIds): OpenPlayTeam {
            $team = OpenPlayTeam::query()->create([
                'open_play_session_id' => $session->id,
                'name' => $name,
                'seed' => $request->input('seed'),
            ]);

            foreach ($participantIds as $participantId) {
                OpenPlayTeamMember::query()->create([
                    'open_play_team_id' => $team->id,
                    'open_play_participant_id' => $participantId,
                ]);
            }

            return $team;
        });

        $this->auditLog->log('open_play.team.created', $team, (int) $session->tenant_id, $request->user(), null, ['name' => $team->name]);

        return $this->successResponse(
            data: $this->teamPayload($team->fresh(['members.participant.user'])),
            message: 'Team created.',
            code: Response::HTTP_CREATED,
        );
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

    private function canViewSession(OpenPlaySession $session, ?int $viewerId): bool
    {
        if ($viewerId !== null && Contract::canManageOpenPlay($session, $viewerId)) {
            return true;
        }

        if ($viewerId !== null && $session->participants
            ->contains(fn ($p) => (int) $p->user_id === $viewerId && $p->status !== 'cancelled')) {
            return true;
        }

        // Drafts stay invisible until published.
        if ($session->status === SessionStatus::Draft) {
            return false;
        }

        $legacy = Contract::openPlayStatus($session);

        return ! in_array($legacy, ['pending_approval', 'rejected'], true);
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
            ->exists();
    }

    private function teamPayload(OpenPlayTeam $team): array
    {
        return [
            'id' => (string) $team->id,
            'name' => (string) $team->name,
            'seed' => $team->seed,
            'status' => (string) $team->status,
            'members' => $team->members->map(fn (OpenPlayTeamMember $member) => [
                'participant_id' => (string) $member->open_play_participant_id,
                'user_id' => $member->participant?->user_id !== null ? (string) $member->participant->user_id : null,
                'name' => (string) ($member->participant?->user?->name ?? 'Player'),
                'status' => (string) ($member->participant?->status ?? 'unknown'),
            ])->values()->all(),
        ];
    }

    /**
     * Court fee charged to community/personal organizers for using venue courts.
     * Venue-hosted sessions carry no court fee.
     */
    private function courtFeeFor(string $type, $courts, Carbon $starts, Carbon $ends): string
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

        $venue = Tenant::query()->with(['venueProfile'])
            ->find((int) $request->input('venue_id', $existing?->tenant_id ?? 0));

        if ($venue === null) {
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
            if (! $request->user()->canStartClub()) {
                return ['error' => $this->errorResponse(
                    message: 'Only organizer accounts can host sessions under their own name.',
                    code: Response::HTTP_FORBIDDEN,
                )];
            }
        }

        if ($type === 'venue' && $venue->id !== $organizerId) {
            return ['error' => $this->fieldError('venue_id', "A venue's own sessions are played on its own courts.")];
        }

        $settings = Contract::settings($venue->venueProfile);

        if (Contract::club($venue)['status'] !== 'active') {
            return ['error' => $this->fieldError('venue_id', "{$venue->name} isn't taking bookings right now.")];
        }

        if ($type !== 'venue' && ! ($settings['allow_player_open_play'] ?? true)) {
            return ['error' => $this->fieldError('venue_id', "{$venue->name} doesn't host outside sessions. Choose another venue.")];
        }

        $timezone = (string) ($venue->venueProfile?->timezone ?: 'Asia/Manila');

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

        if ($existing === null && $starts->isPast()) {
            return ['error' => $this->fieldError('starts_at', 'That time has already passed.')];
        }

        try {
            if ($request->filled('registration_deadline')) {
                $deadline = Carbon::parse((string) $request->input('registration_deadline'))->setTimezone($timezone);
            } elseif ($existing?->registration_deadline !== null) {
                $deadline = $existing->registration_deadline->copy()->setTimezone($timezone);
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

        if ((float) $memberFee > (float) $fee) {
            return ['error' => $this->fieldError('member_fee', "Members can't pay more than everyone else.")];
        }

        $capacity = (int) $request->input('capacity', $existing?->max_participants ?? 0);

        if ($existing !== null) {
            $activeCount = $existing->participants()
                ->whereIn('status', ['registered', 'checked_in', 'completed'])
                ->count();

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
        $courts = Court::query()
            ->where('tenant_id', $venue->id)
            ->whereIn('id', $courtIds)
            ->get();

        if ($courts->count() !== count(array_unique($courtIds))) {
            return ['error' => $this->fieldError('court_ids', 'Choose courts at this venue.')];
        }

        foreach ($courts as $court) {
            if (! $this->availability->isAvailable(
                $court,
                $starts->toDateTimeString(),
                $ends->toDateTimeString(),
                null,
                $timezone,
            )) {
                return ['error' => $this->fieldError('court_ids', "{$court->name} is already taken at that time.")];
            }
        }

        $status = $existing !== null
            ? (string) $existing->getRawOriginal('status')
            : (string) $request->input('status', 'published');

        if ($existing === null && $type !== 'venue' && $status === 'published'
            && ($settings['require_open_play_approval'] ?? false)) {
            $status = 'pending_approval';
        }

        return [
            'type' => $type,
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
            'members_only' => $type === 'community' && $request->boolean('members_only'),
            'status' => $status,
        ];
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
