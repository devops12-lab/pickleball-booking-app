<?php

namespace App\Services\OpenPlay;

use App\Enums\MatchLifecycleStatus;
use App\Enums\ParticipantState;
use App\Events\OpenPlay\MatchStarted;
use App\Events\OpenPlay\ScoreUpdated;
use App\Models\AppNotification;
use App\Models\GameMatch;
use App\Models\MatchEvent;
use App\Models\MatchResultSubmission;
use App\Models\OpenPlayCourtAllocation;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Models\User;
use App\Services\UmpireAssignmentManager;
use App\Services\UmpireNotifier;
use App\Support\Compat\MatchEngine;
use App\Support\Compat\MatchScoring;
use App\Support\Compat\NotificationService;
use App\Support\OpenPlay\GameRules;
use App\Support\OpenPlay\ResultConflictException;
use App\Support\OpenPlay\RetriesTransactions;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Manages the lifecycle of individual Open Play matches, integrating with
 * the existing MatchEngine/MatchScoring for live scoring.
 */
class MatchLifecycleManager
{
    use RetriesTransactions;

    public function __construct(
        private readonly CourtAllocator $courtAllocator,
        private readonly QueueManager $queueManager,
    ) {}

    /**
     * Start a match. In `live_scorer` mode, creates a linked GameMatch assigned to
     * the court/match's registered scorer (defaulting to the host). In `manual` mode,
     * starts the court match without requiring live rally scoring.
     */
    public function startMatch(OpenPlayMatch $match, User $actor): ?GameMatch
    {
        $gameMatch = $this->transaction(function () use ($match, $actor): ?GameMatch {
            $locked = OpenPlayMatch::query()->lockForUpdate()->findOrFail($match->id);

            if ($locked->status->isActive()) {
                throw new RuntimeException('This match has already started.');
            }

            $session = $locked->session;

            // Inherit court-level default scoring mode & referee/umpire assignment if not set on the match.
            if ($locked->court_id !== null) {
                $allocation = OpenPlayCourtAllocation::query()
                    ->where('open_play_session_id', $session->id)
                    ->where('court_id', $locked->court_id)
                    ->first();

                if ($allocation !== null) {
                    $hasMatchOverride = $locked->scorer_user_id !== null || ($locked->scorer_tag !== null && $locked->scorer_tag !== '');
                    if (! $hasMatchOverride) {
                        $locked->scoring_mode = $allocation->scoring_mode ?: 'live_scorer';
                        $locked->scorer_user_id = $allocation->scorer_user_id;
                        $locked->scorer_tag = $allocation->scorer_tag;
                    }
                }
            }

            // The live scorer needs an account for every player, so the host scores a guest's match.
            $scoringMode = $this->hasGuest($locked) ? 'manual' : ($locked->scoring_mode ?: 'live_scorer');
            $locked->scoring_mode = $scoringMode;

            $gameMatch = null;
            if ($scoringMode === 'live_scorer') {
                $format = GameRules::for($session, $locked->open_play_group_id);
                $assignedScorer = $locked->scorer_user_id !== null
                    ? (User::query()->find($locked->scorer_user_id) ?? $actor)
                    : $actor;
                $locked->scorer_user_id = $assignedScorer->id;

                [$teamA, $teamB] = $this->teamUserIds($locked, $session);

                $gameMatch = MatchEngine::create([
                    'match_type' => $session->play_mode ?? 'doubles',
                    'category' => 'casual',
                    'format' => $format,
                    'venue_id' => $session->tenant_id,
                    'court_id' => $locked->court_id,
                    'session_id' => $session->id,
                    'first_serving' => 0,
                    'scorer_id' => $assignedScorer->id,
                    'team_0' => $teamA,
                    'team_1' => $teamB,
                ], $actor);

                $gameMatch->status = 'in_progress';
                $gameMatch->started_at = now();
                $gameMatch->save();

                $locked->match_id = $gameMatch->id;
            }

            $locked->started_at = now();
            $locked->save();

            $locked->transitionThroughTo(MatchLifecycleStatus::InProgress, $actor->id);

            // Transition participants to Playing
            $allIds = $locked->allPlayerIds();
            OpenPlayParticipant::query()
                ->where('open_play_session_id', $session->id)
                ->whereIn('id', $allIds)
                ->each(fn (OpenPlayParticipant $p) => $p->transitionThroughTo(ParticipantState::Playing));

            return $gameMatch;
        });

        // Notify assigned external Live Scorer with direct live scorer link
        if ($gameMatch !== null && (int) $gameMatch->scorer_id !== (int) $actor->id) {
            $liveLink = "/matches/{$gameMatch->id}?session={$match->open_play_session_id}";
            $courtName = $match->court?->name ?? 'your assigned court';

            // The notice about the court always opens the match that is on it now.
            $assignment = $match->court_id === null
                ? null
                : app(UmpireAssignmentManager::class)->current($match->session, (int) $match->court_id);

            if ($assignment !== null) {
                AppNotification::query()
                    ->where('user_id', (int) $gameMatch->scorer_id)
                    ->where('dedupe_key', "umpire:assigned:{$assignment->id}")
                    ->update(['link' => $liveLink]);
            }

            NotificationService::notifyOnce(
                "umpire:match-live:{$gameMatch->id}",
                (int) $gameMatch->scorer_id,
                'matches',
                'umpire_match_live',
                "Match live on {$courtName}",
                "{$actor->name} started the match on {$courtName}. Tap to open Live Scorer.",
                $liveLink,
                array_filter([
                    'event_type' => 'open_play',
                    'event_id' => (string) $match->open_play_session_id,
                    'match_id' => (string) $match->id,
                    'court_id' => $match->court_id === null ? null : (string) $match->court_id,
                ]),
            );
        }

        MatchStarted::dispatch(
            $match->open_play_session_id,
            $match->id,
            $match->court_id ?? 0,
            $match->team_a ?? [],
            $match->team_b ?? [],
        );

        return $gameMatch;
    }

    /**
     * Stages the submitted Live Scorer GameMatch result onto the linked OpenPlayMatch
     * as `awaiting_confirmation` so the host sees the submitted scores on the Run Console
     * and explicitly clicks "Record Result" to finalize and record to the leaderboard.
     */
    public function syncCompletedGameMatch(GameMatch $gameMatch, ?int $actorId): ?OpenPlayMatch
    {
        $openPlayMatch = OpenPlayMatch::query()
            ->where('match_id', $gameMatch->id)
            ->first();

        if ($openPlayMatch === null) {
            return null;
        }

        $staged = $this->transaction(function () use ($openPlayMatch, $gameMatch, $actorId): bool {
            $locked = OpenPlayMatch::query()->lockForUpdate()->findOrFail($openPlayMatch->id);

            if ($locked->status->isTerminal() || $locked->status === MatchLifecycleStatus::AwaitingConfirmation) {
                return false;
            }

            $locked->score = $gameMatch->score;
            $locked->winner_side = $gameMatch->winner_side;
            $locked->ended_at = $gameMatch->ended_at ?? now();
            $locked->save();

            $locked->transitionThroughTo(MatchLifecycleStatus::AwaitingConfirmation, $actorId);

            return true;
        });

        $fresh = $openPlayMatch->fresh();

        // The host recorded a result while the umpire was submitting.
        if (! $staged && $fresh?->status === MatchLifecycleStatus::Completed && $gameMatch->winner_side !== null) {
            $this->reportConflictingResult($fresh, $gameMatch, $actorId, $gameMatch->score, (int) $gameMatch->winner_side);
        }

        return $fresh;
    }

    /**
     * Keep a score that disagrees with the final result and tell the host.
     * Sending the same score again changes nothing.
     *
     * @return bool True when the score disagrees with the result on record.
     */
    public function reportConflictingResult(
        OpenPlayMatch $match,
        ?GameMatch $gameMatch,
        ?int $submittedBy,
        ?string $score,
        int $winnerSide,
    ): bool {
        $score = $this->normalizeScore($score);

        if ($this->isSameResult($match, $score, $winnerSide)) {
            return false;
        }

        $submission = $this->transaction(function () use ($match, $gameMatch, $submittedBy, $score, $winnerSide): MatchResultSubmission {
            OpenPlayMatch::query()->lockForUpdate()->findOrFail($match->id);

            return MatchResultSubmission::query()->updateOrCreate(
                [
                    'open_play_match_id' => $match->id,
                    'submitted_by' => $submittedBy,
                    'status' => MatchResultSubmission::STATUS_PENDING,
                ],
                [
                    'match_id' => $gameMatch?->id,
                    'score' => $score,
                    'winner_side' => $winnerSide,
                    'recorded_score' => $match->score,
                    'recorded_winner_side' => $match->winner_side,
                ],
            );
        });

        if ($submission->wasRecentlyCreated || $submission->wasChanged()) {
            $session = $match->session;
            $submitter = $submittedBy === null ? null : User::query()->find($submittedBy);

            NotificationService::notify(
                $session?->host_id === null ? null : (int) $session->host_id,
                'matches',
                'result_conflict',
                "Scores don't match",
                sprintf(
                    '%s sent %s for a match in %s, but %s is already recorded. The recorded result stays until you check it.',
                    $submitter?->name ?? 'The scorer',
                    $score ?? 'a different winner',
                    $session?->title ?? 'your session',
                    $match->score ?? 'another winner',
                ),
                "/sessions/{$match->open_play_session_id}/run",
            );

            if ($match->scorer_user_id !== null && ! in_array((int) $match->scorer_user_id, [(int) $submittedBy, (int) $session?->host_id], true)) {
                app(UmpireNotifier::class)->scoreQuestioned((int) $match->scorer_user_id, $match, (int) $submission->id);
            }
        }

        return true;
    }

    /**
     * Record a scoring event for a live match.
     */
    public function recordScore(
        OpenPlayMatch $match,
        string $eventUuid,
        string $type,
        ?int $winner,
        int $scorerId,
    ): MatchEvent {
        $gameMatch = $this->requireGameMatch($match);

        if (! $match->status->acceptsScoring()) {
            throw new RuntimeException("This match can't be scored right now. Start it first, or check whether it has ended.");
        }

        $event = MatchEngine::recordEvent($gameMatch, $eventUuid, $type, $winner, $scorerId);

        ScoreUpdated::dispatch(
            $match->open_play_session_id,
            $match->id,
            MatchEngine::state($gameMatch),
        );

        return $event;
    }

    /**
     * Undo the last scoring event.
     */
    public function undoLastScore(OpenPlayMatch $match, int $scorerId): ?MatchEvent
    {
        $gameMatch = $this->requireGameMatch($match);

        $lastEvent = $gameMatch->events()->orderByDesc('seq')->first();

        if ($lastEvent === null) {
            return null;
        }

        // Record an undo event
        return MatchEngine::recordEvent($gameMatch, (string) Str::uuid(), 'undo', null, $scorerId);
    }

    /**
     * Submit the final score and trigger completion.
     *
     * @return bool Whether the submission was accepted.
     */
    public function submitScore(OpenPlayMatch $match, int $userId): bool
    {
        $gameMatch = $this->requireGameMatch($match);

        if (! $match->status->acceptsScoring() && $match->status !== MatchLifecycleStatus::InProgress) {
            return false;
        }

        $state = MatchEngine::state($gameMatch);

        if ($state['winner'] === null) {
            return false;
        }

        // Submit via MatchEngine (handles completion for casual matches)
        $submitted = MatchEngine::submit($gameMatch, $userId);

        if ($submitted) {
            $gameMatch->refresh();

            // Submitting staged the score on this match, so read it again first.
            $match->refresh();
            $match->score = $gameMatch->score;
            $match->winner_side = $gameMatch->winner_side;
            $match->ended_at = now();
            $match->save();

            $match->transitionThroughTo(MatchLifecycleStatus::Completed, $userId);
        }

        return $submitted;
    }

    /**
     * Record the host's final result (final score only, no live scoring events).
     *
     * A final result is never replaced here: sending the same one again is
     * harmless and a different one is refused.
     *
     * @return bool True when a new result was recorded, false for a repeat.
     *
     * @throws ResultConflictException When the match already has another result or was cancelled.
     */
    public function submitQuickResult(
        OpenPlayMatch $match,
        ?string $score,
        int $winnerSide,
        int $userId,
        bool $isWalkover = false,
    ): bool {
        return $this->transaction(function () use ($match, $score, $winnerSide, $userId, $isWalkover): bool {
            $locked = OpenPlayMatch::query()->lockForUpdate()->findOrFail($match->id);
            $score = $this->normalizeScore($score);

            if ($locked->status === MatchLifecycleStatus::Completed) {
                if ($this->isSameResult($locked, $score, $winnerSide)) {
                    return false;
                }

                throw new ResultConflictException($locked->score === null
                    ? 'This match already has a final result.'
                    : "This match already has a final result ({$locked->score}).");
            }

            if ($locked->status->isTerminal()) {
                throw new ResultConflictException("This match was cancelled, so a result can't be recorded.");
            }

            if ($locked->stage === 'playoff' && (empty($locked->team_a) || empty($locked->team_b))) {
                throw new ResultConflictException('This playoff match is still waiting for a team.');
            }

            // Nobody finished this game, so it stays out of the players' totals.
            if ($isWalkover) {
                $this->voidGameMatch($locked, 'Walkover', $userId);
            }

            $gameMatch = $locked->match_id === null ? null : GameMatch::query()->find($locked->match_id);
            $session = OpenPlaySession::query()->find($locked->open_play_session_id);
            $ranked = ! $isWalkover && (bool) ($session?->is_ranked ?? false);

            // A ranked result needs a match record to rate, even when nobody
            // kept score live.
            if ($gameMatch === null && $ranked && $session !== null) {
                $gameMatch = $this->rankedMatchRecord($locked, $session, $userId);
            }

            // Keep the umpire's score when the host records something else.
            if ($locked->status === MatchLifecycleStatus::AwaitingConfirmation
                && $locked->winner_side !== null
                && ! $this->isSameResult($locked, $score, $winnerSide)) {
                MatchResultSubmission::query()->create([
                    'open_play_match_id' => $locked->id,
                    'match_id' => $gameMatch?->id,
                    'submitted_by' => $gameMatch?->submitted_by,
                    'score' => $locked->score,
                    'winner_side' => $locked->winner_side,
                    'recorded_score' => $score,
                    'recorded_winner_side' => $winnerSide,
                    'status' => MatchResultSubmission::STATUS_OVERRIDDEN,
                    'reviewed_by' => $userId,
                    'reviewed_at' => now(),
                ]);
            }

            $locked->score = $score;
            $locked->winner_side = $winnerSide;
            $locked->ended_at = now();
            $locked->save();

            $locked->transitionThroughTo(MatchLifecycleStatus::Completed, $userId);

            // The umpire's live match shows the same final result and stops scoring.
            if ($gameMatch !== null) {
                MatchEngine::applyHostResult($gameMatch, $userId, $winnerSide, $score, $ranked);
            }

            return true;
        });
    }

    private function hasGuest(OpenPlayMatch $match): bool
    {
        return OpenPlayParticipant::query()->whereIn('id', $match->allPlayerIds())->whereNull('user_id')->exists();
    }

    /**
     * Each side's players as user ids. Open play teams store participant ids.
     *
     * @return array{0: list<int>, 1: list<int>}
     */
    private function teamUserIds(OpenPlayMatch $match, OpenPlaySession $session): array
    {
        $userIdsByParticipantId = OpenPlayParticipant::query()
            ->where('open_play_session_id', $session->id)
            ->whereIn('id', $match->allPlayerIds())
            ->pluck('user_id', 'id');

        $toUserIds = fn (?array $participantIds): array => collect($participantIds ?? [])
            ->map(fn ($id) => (int) ($userIdsByParticipantId[(int) $id] ?? 0))
            ->filter()
            ->values()
            ->all();

        return [$toUserIds($match->team_a), $toUserIds($match->team_b)];
    }

    /**
     * A finished-match record for a ranked result that was scored by hand.
     * Null when the sides don't make a full singles or doubles match, so the
     * result can't be rated.
     */
    private function rankedMatchRecord(OpenPlayMatch $match, OpenPlaySession $session, int $userId): ?GameMatch
    {
        $actor = User::query()->find($userId);
        $type = ($session->play_mode ?? 'doubles') === 'singles' ? 'singles' : 'doubles';
        $size = $type === 'singles' ? 1 : 2;
        [$teamA, $teamB] = $this->teamUserIds($match, $session);
        $everyone = [...$teamA, ...$teamB];

        if ($actor === null
            || count($teamA) !== $size
            || count($teamB) !== $size
            || count(array_unique($everyone)) !== count($everyone)) {
            return null;
        }

        $gameMatch = MatchEngine::create([
            'match_type' => $type,
            'category' => 'casual',
            'format' => GameRules::for($session, $match->open_play_group_id),
            'venue_id' => $session->tenant_id,
            'court_id' => $match->court_id,
            'session_id' => $session->id,
            'first_serving' => 0,
            'scorer_id' => $userId,
            'team_0' => $teamA,
            'team_1' => $teamB,
        ], $actor);

        $match->match_id = $gameMatch->id;
        $match->save();

        return $gameMatch;
    }

    /**
     * Get the live scoring state for a match.
     *
     * @return array<string, mixed>|null
     */
    public function getMatchState(OpenPlayMatch $match): ?array
    {
        if ($match->match_id === null) {
            return null;
        }

        $gameMatch = GameMatch::query()->with('events')->find($match->match_id);

        if ($gameMatch === null) {
            return null;
        }

        return MatchEngine::state($gameMatch);
    }

    /**
     * Void a match. A playoff match can only be voided when its whole session
     * ends, because the bracket needs a winner from every match.
     */
    public function voidMatch(OpenPlayMatch $match, string $reason, int $actorId, bool $isSessionClosing = false): void
    {
        $this->transaction(function () use ($match, $reason, $actorId, $isSessionClosing): void {
            if ($match->status === MatchLifecycleStatus::Completed) {
                throw new ResultConflictException("This match already has a final result, so it can't be cancelled.");
            }

            if ($match->stage === 'playoff' && ! $isSessionClosing) {
                throw new ResultConflictException('A playoff match needs a winner so the bracket can continue. Choose which team goes through instead.');
            }

            $target = $match->status->isPreStart()
                ? MatchLifecycleStatus::Cancelled
                : MatchLifecycleStatus::Voided;

            $match->transitionThroughTo($target, $actorId, $reason);

            $this->voidGameMatch($match, $reason, $actorId);

            // Free the court and put the players back in line.
            $allocation = $this->courtAllocator->findByMatch($match);
            if ($allocation !== null) {
                $this->courtAllocator->releaseCourt($allocation);
            }

            $participants = OpenPlayParticipant::query()
                ->where('open_play_session_id', $match->open_play_session_id)
                ->whereIn('id', $match->allPlayerIds())
                ->whereIn('participant_state', [
                    ParticipantState::Reserved->value,
                    ParticipantState::Called->value,
                    ParticipantState::OnCourt->value,
                    ParticipantState::Playing->value,
                ])
                ->get();

            foreach ($participants as $participant) {
                $participant->transitionThroughTo(ParticipantState::Waiting, $actorId);
                $participant->queue_since = now();
                $participant->save();
            }

            $this->queueManager->bumpVersion($match->session);

            if (! $isSessionClosing && $match->scorer_user_id !== null && (int) $match->scorer_user_id !== $actorId) {
                app(UmpireNotifier::class)->matchCancelled((int) $match->scorer_user_id, $match);
            }
        });
    }

    /**
     * Stop the linked live scoring match, if there is one.
     */
    private function voidGameMatch(OpenPlayMatch $match, string $reason, int $actorId): void
    {
        $gameMatch = $match->match_id === null ? null : GameMatch::query()->find($match->match_id);

        if ($gameMatch === null || $gameMatch->status === 'voided') {
            return;
        }

        if ($gameMatch->status === 'completed') {
            // Takes the match back out of the players' totals.
            MatchEngine::reverse($gameMatch, $actorId, $reason);

            return;
        }

        $gameMatch->status = 'voided';
        $gameMatch->void_reason = $reason;
        $gameMatch->ended_at ??= now();
        $gameMatch->save();
    }

    /**
     * Pause a live match.
     */
    public function pauseMatch(OpenPlayMatch $match, int $actorId): void
    {
        $match->transitionTo(MatchLifecycleStatus::Paused, $actorId);
    }

    /**
     * Resume a paused match.
     */
    public function resumeMatch(OpenPlayMatch $match, int $actorId): void
    {
        $match->transitionTo(MatchLifecycleStatus::InProgress, $actorId);
    }

    private function normalizeScore(?string $score): ?string
    {
        return $score === null || trim($score) === '' ? null : trim($score);
    }

    /**
     * A winner sent without a score agrees with any score for that winner.
     */
    private function isSameResult(OpenPlayMatch $match, ?string $score, int $winnerSide): bool
    {
        return $match->winner_side !== null
            && (int) $match->winner_side === $winnerSide
            && ($score === null || $score === $match->score);
    }

    private function requireGameMatch(OpenPlayMatch $match): GameMatch
    {
        if ($match->match_id === null) {
            throw new RuntimeException('This match has no score sheet yet. Start the match first.');
        }

        $gameMatch = GameMatch::query()->with('events')->find($match->match_id);

        if ($gameMatch === null) {
            throw new RuntimeException('The score sheet for this match is missing. Cancel the match and create it again.');
        }

        return $gameMatch;
    }
}
