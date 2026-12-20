<?php

namespace App\Services\OpenPlay;

use App\Enums\MatchLifecycleStatus;
use App\Enums\ParticipantState;
use App\Events\OpenPlay\MatchStarted;
use App\Events\OpenPlay\ScoreUpdated;
use App\Models\GameMatch;
use App\Models\MatchEvent;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Models\User;
use App\Support\Compat\MatchEngine;
use App\Support\Compat\MatchScoring;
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
     * Start a match by creating a GameMatch record and transitioning to InProgress.
     */
    public function startMatch(OpenPlayMatch $match, User $scorer): GameMatch
    {
        $gameMatch = $this->transaction(function () use ($match, $scorer): GameMatch {
            $locked = OpenPlayMatch::query()->lockForUpdate()->findOrFail($match->id);

            if ($locked->status->isActive()) {
                throw new RuntimeException('Match is already in progress.');
            }

            $session = $locked->session;
            $format = $this->buildMatchFormat($session);

            // Open Play teams store participant ids; MatchPlayer expects user ids.
            $userIdsByParticipantId = OpenPlayParticipant::query()
                ->where('open_play_session_id', $session->id)
                ->whereIn('id', $locked->allPlayerIds())
                ->pluck('user_id', 'id');

            $toUserIds = fn (?array $participantIds): array => collect($participantIds ?? [])
                ->map(fn ($id) => (int) ($userIdsByParticipantId[(int) $id] ?? 0))
                ->filter()
                ->values()
                ->all();

            // Create the generic GameMatch record for scoring
            $gameMatch = MatchEngine::create([
                'match_type' => $session->play_mode ?? 'doubles',
                'category' => 'casual', // Open Play matches auto-complete without confirmation
                'format' => $format,
                'venue_id' => $session->tenant_id,
                'court_id' => $locked->court_id,
                'session_id' => $session->id,
                'first_serving' => 0,
                'scorer_id' => $scorer->id,
                'team_0' => $toUserIds($locked->team_a),
                'team_1' => $toUserIds($locked->team_b),
            ], $scorer);

            // Start the GameMatch
            $gameMatch->status = 'in_progress';
            $gameMatch->started_at = now();
            $gameMatch->save();

            // Link and transition the OpenPlayMatch
            $locked->match_id = $gameMatch->id;
            $locked->started_at = now();
            $locked->save();

            $locked->transitionThroughTo(MatchLifecycleStatus::InProgress, $scorer->id);

            // Transition participants to Playing
            $allIds = $locked->allPlayerIds();
            OpenPlayParticipant::query()
                ->where('open_play_session_id', $session->id)
                ->whereIn('id', $allIds)
                ->each(fn (OpenPlayParticipant $p) => $p->transitionThroughTo(ParticipantState::Playing));

            return $gameMatch;
        });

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
            throw new RuntimeException('Match is not in a scoring-eligible state.');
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

            // Update the OpenPlayMatch with final score data
            $match->score = $gameMatch->score;
            $match->winner_side = $gameMatch->winner_side;
            $match->ended_at = now();
            $match->save();

            $match->transitionThroughTo(MatchLifecycleStatus::Completed, $userId);
        }

        return $submitted;
    }

    /**
     * Submit a quick result (final score only, no live scoring events).
     */
    public function submitQuickResult(
        OpenPlayMatch $match,
        ?string $score,
        int $winnerSide,
        int $userId,
    ): void {
        $this->transaction(function () use ($match, $score, $winnerSide, $userId): void {
            $locked = OpenPlayMatch::query()->lockForUpdate()->findOrFail($match->id);

            $score = $score === null || trim($score) === '' ? null : trim($score);

            $locked->score = $score;
            $locked->winner_side = $winnerSide;
            $locked->ended_at = now();
            $locked->save();

            $locked->transitionThroughTo(MatchLifecycleStatus::Completed, $userId);
        });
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
     * Void a match.
     */
    public function voidMatch(OpenPlayMatch $match, string $reason, int $actorId): void
    {
        $this->transaction(function () use ($match, $reason, $actorId): void {
            $target = $match->status->isPreStart()
                ? MatchLifecycleStatus::Cancelled
                : MatchLifecycleStatus::Voided;

            $match->transitionThroughTo($target, $actorId, $reason);

            // Void the GameMatch if it exists
            if ($match->match_id !== null) {
                $gameMatch = GameMatch::query()->find($match->match_id);
                if ($gameMatch !== null && $gameMatch->status !== 'voided') {
                    $gameMatch->status = 'void';
                    $gameMatch->void_reason = $reason;
                    $gameMatch->save();
                }
            }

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
        });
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

    /**
     * Build the scoring format config from session defaults.
     *
     * @return array{target: int, win_by: int, best_of: int, scoring: string}
     */
    private function buildMatchFormat(OpenPlaySession $session): array
    {
        $config = $session->queue_config;

        if (is_array($config) && isset($config['scoring'])) {
            return [
                'target' => (int) ($config['scoring']['target'] ?? 11),
                'win_by' => (int) ($config['scoring']['win_by'] ?? 2),
                'best_of' => (int) ($config['scoring']['best_of'] ?? 1),
                'scoring' => ($config['scoring']['type'] ?? 'side_out') === 'rally' ? 'rally' : 'side_out',
            ];
        }

        return [
            'target' => 11,
            'win_by' => 2,
            'best_of' => 1,
            'scoring' => 'side_out',
        ];
    }

    private function requireGameMatch(OpenPlayMatch $match): GameMatch
    {
        if ($match->match_id === null) {
            throw new RuntimeException('No GameMatch record linked to this Open Play match.');
        }

        $gameMatch = GameMatch::query()->with('events')->find($match->match_id);

        if ($gameMatch === null) {
            throw new RuntimeException("GameMatch #{$match->match_id} not found.");
        }

        return $gameMatch;
    }
}
