<?php

namespace App\Support\OpenPlay;

use App\Enums\CompetitionStage;
use App\Enums\MatchLifecycleStatus;
use App\Enums\ParticipantState;
use App\Models\GameMatch;
use App\Models\MatchResultSubmission;
use App\Models\OpenPlayCourtAllocation;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Services\OpenPlay\CourtAllocator;
use App\Services\OpenPlay\FixedPairs;
use App\Services\OpenPlay\LeaderboardService;
use App\Services\OpenPlay\MatchLifecycleManager;
use App\Services\OpenPlay\QualificationService;
use App\Services\OpenPlay\QueueManager;
use App\Services\OpenPlay\SkillGroups;
use App\Support\Compat\MatchEngine;
use App\Support\Compat\QueueView;
use Illuminate\Support\Collection;

/**
 * Assembles the consolidated dashboard payload for the session management UI.
 *
 * Composes data from QueueView, CourtAllocator, active match states,
 * and standings to produce a single response for the dashboard endpoint.
 */
class DashboardView
{
    /** Enough finished matches for the host to find one that needs a correction. */
    private const RECENT_MATCHES = 20;

    public function __construct(
        private readonly QueueManager $queueManager,
        private readonly CourtAllocator $courtAllocator,
        private readonly MatchLifecycleManager $matchLifecycleManager,
        private readonly ?LeaderboardService $leaderboardService = null,
    ) {}

    private function leaderboard(): LeaderboardService
    {
        return $this->leaderboardService ?? app(LeaderboardService::class);
    }

    /**
     * Build the full dashboard state for a session.
     *
     * @return array<string, mixed>
     */
    public function build(OpenPlaySession $session): array
    {
        $session->loadMissing([
            'participants.user.playerProfile',
            'matches',
            'courts',
            'court',
        ]);
        $allocations = $this->courtAllocator->getCourtStatus($session);

        return [
            'session' => $this->sessionSummary($session),
            'courts' => $this->courtStatus($session, $allocations),
            'up_next' => $this->upNextMatches($session, $allocations),
            'recommendations' => $this->recommendations($session),
            'qualifying' => app(QualificationService::class)->qualifyingStatus($session),
            'queue' => $this->queueState($session, $allocations),
            'standings' => $this->standings($session),
            'recent_matches' => $this->recentMatches($session),
            'result_reviews' => $this->resultReviews($session),
            'timer' => $this->timer($session),
            'groups' => GroupView::live($session),
            'schedules' => ScheduleView::live($session),
            'allow_mixed' => SkillGroups::allowsMixing($session),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function recommendations(OpenPlaySession $session): array
    {
        return $session->matches()
            ->where('status', MatchLifecycleStatus::Proposed->value)
            ->with('court')
            ->orderBy('proposed_at')
            ->get()
            ->map(fn (OpenPlayMatch $match): array => [
                'id' => (string) $match->id,
                'match_number' => (int) $match->match_number,
                'court_id' => $match->court_id !== null ? (string) $match->court_id : null,
                'court_name' => $match->court?->name,
                'team_a' => $this->formatTeam($match, 'team_a', $session),
                'team_b' => $this->formatTeam($match, 'team_b', $session),
                'proposed_at' => $match->proposed_at?->toIso8601String(),
            ])
            ->values()
            ->all();
    }

    /** @return list<list<string>> */
    private function partnerPairs(OpenPlaySession $session): array
    {
        return array_map(
            fn (array $pair): array => array_map('strval', $pair),
            FixedPairs::among($session, $session->participants()->whereIn('status', OpenPlayParticipant::SEATED)->pluck('id')->map(fn ($id): int => (int) $id)),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function sessionSummary(OpenPlaySession $session): array
    {
        return [
            'id' => (string) $session->id,
            'title' => (string) $session->title,
            'status' => $session->status->value,
            'status_label' => $session->status->label(),
            'automation_mode' => $session->automationMode()->value,
            'automation_mode_label' => $session->automationMode()->label(),
            'automation_paused' => (bool) $session->automation_paused,
            'competition_stage' => $session->competitionStage()->value,
            'competition_stage_label' => $session->competitionStage()->label(),
            'min_qualifying_games' => $session->min_qualifying_games,
            'max_qualifying_games' => $session->max_qualifying_games,
            'max_consecutive_games' => $session->max_consecutive_games,
            'min_rest_minutes' => $session->min_rest_minutes,
            'playoff_config' => $session->playoff_config,
            'play_mode' => $session->play_mode ?? 'doubles',
            // Registered pairs, so matches made offline keep partners together.
            'partner_pairs' => $session->team_mode === 'fixed_partners' ? $this->partnerPairs($session) : null,
            'players_per_match' => ($session->play_mode ?? 'doubles') === 'singles' ? 2 : 4,
            'match_format' => $session->match_format ?? 'fair_queue',
            'rotation_strategy_label' => $session->rotationStrategy()->label(),
            'starts_at' => $session->starts_at?->toIso8601String(),
            'ends_at' => $session->ends_at?->toIso8601String(),
            'participant_count' => $session->participants
                ->whereIn('status', OpenPlayParticipant::SEATED)
                ->count(),
            'max_participants' => $session->max_participants,
            'queue_version' => (int) $session->queue_version,
        ];
    }

    /**
     * @param  Collection<int, OpenPlayCourtAllocation>  $allocations
     * @return list<array<string, mixed>>
     */
    private function courtStatus(OpenPlaySession $session, Collection $allocations): array
    {
        $allocations->loadMissing(['scorerUser:id,name', 'currentMatch.scorerUser:id,name']);

        $groupOfCourt = $session->courts->mapWithKeys(fn ($court): array => [(int) $court->id => $court->pivot->open_play_group_id]);

        return $allocations->map(function ($allocation) use ($session, $groupOfCourt) {
            $matchData = null;
            $courtScoringMode = $allocation->scoring_mode ?: 'live_scorer';
            $courtScorer = $allocation->scorerUser !== null ? [
                'id' => (string) $allocation->scorerUser->id,
                'name' => (string) $allocation->scorerUser->name,
            ] : null;

            if ($allocation->currentMatch !== null) {
                $match = $allocation->currentMatch;
                $matchMode = $match->scoring_mode ?: $courtScoringMode;
                $matchScorer = $match->scorerUser !== null ? [
                    'id' => (string) $match->scorerUser->id,
                    'name' => (string) $match->scorerUser->name,
                ] : ($matchMode === 'live_scorer' ? $courtScorer : null);

                $matchData = [
                    'id' => (string) $match->id,
                    'stage' => $match->stage ?? 'qualifying',
                    'round_number' => $match->round_number === null ? null : (int) $match->round_number,
                    'round_name' => $match->round_name,
                    'rules' => $this->rules($session, $match),
                    'group_id' => $match->open_play_group_id === null ? null : (string) $match->open_play_group_id,
                    'game_match_id' => $match->match_id ? (string) $match->match_id : null,
                    'scoring_mode' => $matchMode,
                    'scorer_tag' => $matchMode === 'manual' ? ($match->scorer_tag ?? $allocation->scorer_tag) : null,
                    'scorer' => $matchMode === 'live_scorer' ? $matchScorer : null,
                    'team_a' => $this->formatTeam($match, 'team_a', $session),
                    'team_b' => $this->formatTeam($match, 'team_b', $session),
                    'score' => $match->score,
                    'winner_side' => $match->winner_side,
                    'status' => $match->status->value,
                    'started_at' => $match->started_at?->toIso8601String(),
                    'duration_minutes' => $match->started_at
                        ? (int) now()->diffInMinutes($match->started_at)
                        : null,
                ];

                // Add live scoring state if available
                $liveState = $this->matchLifecycleManager->getMatchState($match);
                if ($liveState !== null) {
                    $matchData['live_state'] = $liveState;
                }
            }

            return [
                'court_id' => (string) $allocation->court_id,
                'court_name' => (string) ($allocation->court?->name ?? 'Court'),
                'group_id' => isset($groupOfCourt[(int) $allocation->court_id]) ? (string) $groupOfCourt[(int) $allocation->court_id] : null,
                'status' => $allocation->status->value,
                // Set while a match finishes on a court the host already stopped.
                'hold_status' => $allocation->hold_status?->value,
                'hold_reason' => $allocation->hold_reason,
                'scoring_mode' => $courtScoringMode,
                'scorer_tag' => $courtScoringMode === 'manual' ? $allocation->scorer_tag : null,
                'scorer' => $courtScoringMode === 'live_scorer' ? $courtScorer : null,
                'current_match' => $matchData,
            ];
        })->values()->all();
    }

    /**
     * @param  Collection<int, OpenPlayCourtAllocation>  $allocations
     * @return list<array<string, mixed>>
     */
    private function upNextMatches(OpenPlaySession $session, Collection $allocations): array
    {
        $stage = $session->competitionStage();

        if ($stage === CompetitionStage::Completed) {
            return [];
        }

        // A match that already sits on a court is the present match, not an upcoming one.
        $onCourtMatchIds = $allocations
            ->pluck('current_match_id')
            ->filter()
            ->map(fn ($id): int => (int) $id)
            ->all();

        $query = $session->matches()
            ->whereIn('status', ['generated', 'reserved', 'called', 'court_assigned', 'ready'])
            ->whereNotIn('id', $onCourtMatchIds);

        if ($stage === CompetitionStage::Playoffs) {
            $query
                ->where('stage', 'playoff')
                ->where('is_bye', false)
                ->orderByRaw('case when queued_next_at is null then 1 else 0 end')
                ->orderBy('queued_next_at')
                ->orderBy('round_number')
                ->orderByRaw("case when bracket_side in ('winners','losers') then 0 when bracket_side = 'third_place' then 1 when bracket_side = 'grand_final' then 2 else 3 end")
                ->orderBy('slot_index');
        } else {
            $query
                ->where(function ($q): void {
                    $q->where('stage', 'qualifying')->orWhereNull('stage')
                        // One group can be in its playoffs while the others play on.
                        ->orWhere(fn ($playoff) => $playoff->whereNotNull('open_play_group_id')->where('is_bye', false));
                })
                // A match called while every court was busy goes first.
                ->orderByRaw('case when queued_next_at is null then 1 else 0 end')
                ->orderBy('queued_next_at')
                ->orderBy('created_at');
        }

        return $query
            ->get()
            ->filter(fn (OpenPlayMatch $match): bool => ! empty($match->team_a) && ! empty($match->team_b))
            ->take(8)
            ->map(fn (OpenPlayMatch $match) => [
                'id' => (string) $match->id,
                'match_number' => $match->match_number !== null ? (int) $match->match_number : null,
                'stage' => $match->stage ?? 'qualifying',
                'bracket_side' => $match->bracket_side,
                'round_name' => $match->round_name,
                'team_a' => $this->formatTeam($match, 'team_a', $session),
                'team_b' => $this->formatTeam($match, 'team_b', $session),
                'status' => $match->status->value,
                'court_id' => $match->court_id ? (string) $match->court_id : null,
                'group_id' => $match->open_play_group_id === null ? null : (string) $match->open_play_group_id,
                'created_at' => $match->created_at?->toIso8601String(),
            ])
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, OpenPlayCourtAllocation>  $allocations
     * @return array<string, mixed>
     */
    private function queueState(OpenPlaySession $session, Collection $allocations): array
    {
        $ranked = $this->queueManager->rankQueue($session);
        // The queue is read fresh, so hand it the people already loaded with the session.
        $people = $session->participants->keyBy('id');
        $ranked->each(fn (OpenPlayParticipant $p) => $people->has($p->id) ? $p->setRelation('user', $people[$p->id]->user) : null);
        $rankedIds = $ranked->pluck('id')->map(fn ($id): int => (int) $id)->all();

        $activeMatches = $session->matches()
            ->whereIn('status', ['generated', 'reserved', 'called', 'court_assigned', 'ready', 'in_progress', 'paused'])
            ->get();

        $matchByParticipant = [];
        foreach ($activeMatches as $match) {
            foreach ($match->allPlayerIds() as $participantId) {
                $matchByParticipant[(int) $participantId] = $match;
            }
        }

        $participantEntry = function ($p, int $position) use ($matchByParticipant): array {
            $state = $p->participant_state;
            $since = $p->queue_since ?? $p->created_at ?? now();
            $match = $matchByParticipant[(int) $p->id] ?? null;

            return [
                'participant_id' => (string) $p->id,
                'player' => QueueView::player($p),
                'position' => $position,
                'state' => $state?->value ?? (string) $p->status,
                'state_label' => $state?->label() ?? ucfirst((string) $p->status),
                'games_played' => (int) $p->games_played,
                'fairness_score' => round((float) $p->fairness_score, 4),
                'waiting_since' => $since->toIso8601String(),
                'waiting_minutes' => $position > 0 ? (int) max(0, now()->diffInMinutes($since)) : 0,
                'last_played_at' => $p->last_played_at?->toIso8601String(),
                'consecutive_sits' => (int) $p->consecutive_sits,
                'unique_partners_count' => (int) $p->unique_partners_count,
                'unique_opponents_count' => (int) $p->unique_opponents_count,
                'match_id' => $match?->id ? (string) $match->id : null,
                'match_status' => $match?->status?->value,
                'court_id' => $match?->court_id ? (string) $match->court_id : null,
                'group_id' => $p->open_play_group_id === null ? null : (string) $p->open_play_group_id,
            ];
        };

        // Places count within a skill group; without groups there is one line.
        $places = [];
        $entries = $ranked->values()
            ->map(function ($p) use ($participantEntry, &$places): array {
                $line = (int) $p->open_play_group_id;

                return $participantEntry($p, $places[$line] = ($places[$line] ?? 0) + 1);
            })
            ->all();

        $hasGroups = $session->groups()->exists();
        $activeStates = [
            ParticipantState::Reserved->value,
            ParticipantState::Called->value,
            ParticipantState::OnCourt->value,
            ParticipantState::Playing->value,
            ParticipantState::Resting->value,
            ParticipantState::Unavailable->value,
            ParticipantState::CheckedIn->value,
        ];

        foreach ($session->participants as $participant) {
            if (in_array((int) $participant->id, $rankedIds, true)) {
                continue;
            }

            $state = $participant->participant_state?->value ?? (string) $participant->status;
            $needsGroup = $hasGroups && $participant->open_play_group_id === null && $state === ParticipantState::Waiting->value;
            if ($needsGroup || in_array($state, $activeStates, true)) {
                $entries[] = $participantEntry($participant, 0);
            }
        }

        $waitMinutes = $ranked->map(function ($p): int {
            $since = $p->queue_since ?? $p->created_at ?? now();

            return (int) max(0, now()->diffInMinutes($since));
        });

        return [
            'total_waiting' => $ranked->count(),
            'avg_wait_minutes' => round($waitMinutes->avg() ?: 0, 1),
            'longest_wait_minutes' => (int) ($waitMinutes->max() ?: 0),
            'estimated_wait_minutes' => $hasGroups ? null : WaitEstimate::for($session)->minutes($ranked->count(), $this->openCourtIds($allocations)),
            'participants' => $entries,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function standings(OpenPlaySession $session): array
    {
        // One ranking rule for the board, the standings page and the API.
        return $this->leaderboard()->entries($session)->all();
    }

    /**
     * What a match is played to. A match being scored keeps the rules it started with.
     *
     * @return array<string, mixed>
     */
    private function rules(OpenPlaySession $session, OpenPlayMatch $match): array
    {
        $gameMatch = $match->match_id === null ? null : GameMatch::query()->find($match->match_id);

        return $gameMatch === null
            ? GameRules::for($session, $match->open_play_group_id)
            : MatchEngine::format($gameMatch);
    }

    /**
     * @param  Collection<int, OpenPlayCourtAllocation>  $allocations
     * @return list<int>
     */
    private function openCourtIds(Collection $allocations): array
    {
        return $allocations
            ->reject(fn (OpenPlayCourtAllocation $allocation): bool => $allocation->hold_status !== null || $allocation->status->isHeld())
            ->map(fn (OpenPlayCourtAllocation $allocation): int => (int) $allocation->court_id)
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function recentMatches(OpenPlaySession $session): array
    {
        return $session->matches()
            ->where('status', 'completed')
            ->where('is_bye', false)
            ->withExists(['submissions as has_pending_review' => fn ($query) => $query
                ->where('status', MatchResultSubmission::STATUS_PENDING)])
            ->orderByDesc('ended_at')
            ->limit(self::RECENT_MATCHES)
            ->get()
            ->map(fn (OpenPlayMatch $match) => [
                'id' => (string) $match->id,
                'team_a' => $this->formatTeam($match, 'team_a', $session),
                'team_b' => $this->formatTeam($match, 'team_b', $session),
                'score' => $match->score,
                'winner_side' => $match->winner_side,
                'stage' => $match->stage ?? 'qualifying',
                'round_name' => $match->round_name,
                'group_id' => $match->open_play_group_id === null ? null : (string) $match->open_play_group_id,
                'under_review' => (bool) $match->has_pending_review,
                'ended_at' => $match->ended_at?->toIso8601String(),
            ])
            ->values()
            ->all();
    }

    /**
     * Scores from players and umpires that disagree with the recorded result.
     *
     * @return list<array<string, mixed>>
     */
    private function resultReviews(OpenPlaySession $session): array
    {
        return MatchResultSubmission::query()
            ->where('status', MatchResultSubmission::STATUS_PENDING)
            ->whereHas('openPlayMatch', fn ($query) => $query->where('open_play_session_id', $session->id))
            ->with(['openPlayMatch', 'submitter:id,name'])
            ->orderBy('id')
            ->get()
            ->map(fn (MatchResultSubmission $submission): array => [
                'id' => (string) $submission->id,
                'match_id' => (string) $submission->open_play_match_id,
                'team_a' => $this->formatTeam($submission->openPlayMatch, 'team_a', $session),
                'team_b' => $this->formatTeam($submission->openPlayMatch, 'team_b', $session),
                'recorded_score' => $submission->openPlayMatch->score,
                'recorded_winner_side' => $submission->openPlayMatch->winner_side,
                'submitted_score' => $submission->score,
                'submitted_winner_side' => $submission->winner_side,
                'submitted_by' => $submission->submitter?->name ?? 'The scorer',
                'submitted_at' => $submission->updated_at?->toIso8601String(),
            ])
            ->values()
            ->all();
    }

    /**
     * @return array{elapsed_minutes: int|null, remaining_minutes: int|null}
     */
    private function timer(OpenPlaySession $session): array
    {
        $elapsed = null;
        $remaining = null;

        if ($session->starts_at !== null && $session->status->isActive()) {
            $elapsed = (int) $session->starts_at->diffInMinutes(now());

            if ($session->ends_at !== null) {
                $remaining = max(0, (int) now()->diffInMinutes($session->ends_at, false));
            }
        }

        return [
            'elapsed_minutes' => $elapsed,
            'remaining_minutes' => $remaining,
        ];
    }

    /**
     * Format team player IDs into player arrays.
     *
     * @return list<array<string, mixed>>
     */
    private function formatTeam(OpenPlayMatch $match, string $teamKey, OpenPlaySession $session): array
    {
        $ids = $match->{$teamKey} ?? [];

        if (! $session->relationLoaded('participants')) {
            $session->loadMissing('participants.user.playerProfile');
        }

        $participants = $session->participants->keyBy('id');

        return collect($ids)
            ->map(function ($id) use ($participants) {
                $p = $participants->get((int) $id);

                return $p !== null ? QueueView::player($p) : null;
            })
            ->filter()
            ->values()
            ->all();
    }
}
