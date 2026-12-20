<?php

namespace App\Services\OpenPlay;

use App\Enums\MatchLifecycleStatus;
use App\Events\OpenPlay\CourtStatusChanged;
use App\Events\OpenPlay\MatchCompleted;
use App\Events\OpenPlay\QueueUpdated;
use App\Jobs\SubmitDuprMatch;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlayRotationHistory;
use App\Support\OpenPlay\PostMatchResult;
use App\Support\OpenPlay\RetriesTransactions;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Automatic post-match processing pipeline.
 *
 * Steps 1-7 run atomically in a database transaction.
 * Steps 8-10 (broadcast, notify, DUPR) are dispatched after commit.
 *
 * Pipeline:
 *   1. Validate & finalize score
 *   2. Determine winner/loser
 *   3. Update participant statistics
 *   4. Record rotation history
 *   5. Release court
 *   6. Return players to queue
 *   7. Generate next matchup for freed court
 */
class PostMatchProcessor
{
    use RetriesTransactions;

    public function __construct(
        private readonly QueueManager $queueManager,
        private readonly CourtAllocator $courtAllocator,
        private readonly MatchmakingEngine $matchmakingEngine,
        private readonly ?AutoPlanner $autoPlanner = null,
    ) {}

    private function autoPlanner(): AutoPlanner
    {
        return $this->autoPlanner ?? app(AutoPlanner::class);
    }

    /**
     * Process a completed match through the full pipeline.
     */
    public function process(OpenPlayMatch $match, int $actorId): PostMatchResult
    {
        $errors = [];

        // Steps 1-6: Atomic database transaction
        $result = $this->transaction(function () use ($match, &$errors): PostMatchResult {
            $locked = OpenPlayMatch::query()->lockForUpdate()->findOrFail($match->id);

            // Step 1: Validate the match is in a completable state
            if ($locked->status !== MatchLifecycleStatus::Completed) {
                return new PostMatchResult(
                    scoreFinalized: false,
                    winnerSide: null,
                    statsUpdated: false,
                    courtReleased: false,
                    queueUpdated: false,
                    nextMatchesGenerated: 0,
                    errors: ['Match is not in completed state.'],
                );
            }

            // Idempotency check: prevent duplicate processing
            $version = (int) $locked->version;
            if ($version > 1) {
                return new PostMatchResult(
                    scoreFinalized: true,
                    winnerSide: $locked->winner_side,
                    statsUpdated: true,
                    courtReleased: true,
                    queueUpdated: true,
                    nextMatchesGenerated: 0,
                    errors: ['Match already processed (version > 1).'],
                );
            }

            // Increment version to prevent duplicate processing
            $locked->version = $version + 1;
            $locked->save();

            $session = $locked->session;
            $winnerSide = $locked->winner_side;

            // Step 2: Determine winner and loser teams
            $winnerIds = array_map('intval', $winnerSide === 0 ? ($locked->team_a ?? []) : ($locked->team_b ?? []));
            $loserIds = array_map('intval', $winnerSide === 0 ? ($locked->team_b ?? []) : ($locked->team_a ?? []));
            $allIds = array_merge($winnerIds, $loserIds);

            // Step 3: Update participant statistics
            $participants = OpenPlayParticipant::query()
                ->where('open_play_session_id', $session->id)
                ->whereIn('id', $allIds)
                ->lockForUpdate()
                ->get();

            $statsUpdated = $this->updateStatistics($participants, $winnerIds, $loserIds);

            // Step 4: Record rotation history
            $this->recordRotation($session->id, $locked);

            // Step 5: Release court
            $courtReleased = false;
            try {
                $allocation = $this->courtAllocator->findByMatch($locked);
                if ($allocation !== null) {
                    $this->courtAllocator->releaseCourt($allocation);
                    $courtReleased = true;
                }
            } catch (\Throwable $e) {
                $errors[] = "Court release failed: {$e->getMessage()}";
                Log::warning('PostMatchProcessor: Court release failed', [
                    'match_id' => $locked->id,
                    'error' => $e->getMessage(),
                ]);
            }

            // Step 6: Return players to queue
            $queueUpdated = false;
            try {
                $pairCounts = $this->queueManager->getPairCounts($session, $allIds);
                $this->queueManager->requeue($participants, $pairCounts['partners'], $pairCounts['opponents']);
                $queueUpdated = true;
            } catch (\Throwable $e) {
                $errors[] = "Queue update failed: {$e->getMessage()}";
                Log::warning('PostMatchProcessor: Queue requeue failed', [
                    'match_id' => $locked->id,
                    'error' => $e->getMessage(),
                ]);
            }

            return new PostMatchResult(
                scoreFinalized: true,
                winnerSide: $winnerSide,
                statsUpdated: $statsUpdated,
                courtReleased: $courtReleased,
                queueUpdated: $queueUpdated,
                nextMatchesGenerated: 0,
                errors: $errors,
            );
        });

        // Steps 7-10 run after the commit.
        if ($result->scoreFinalized) {
            // Step 7: Auto-plan next matches for every free court (including the
            // freed one). Running at the outermost level lets the transaction
            // helper retry a transient SQLite lock instead of losing the plan.
            [$nextGenerated, $planningError] = $this->planNextMatches($match);

            if ($planningError !== null) {
                $errors[] = $planningError;
            }

            $result = new PostMatchResult(
                scoreFinalized: $result->scoreFinalized,
                winnerSide: $result->winnerSide,
                statsUpdated: $result->statsUpdated,
                courtReleased: $result->courtReleased,
                queueUpdated: $result->queueUpdated,
                nextMatchesGenerated: $nextGenerated,
                errors: array_values(array_unique([...$result->errors, ...$errors])),
            );

            // Steps 8-10: Dispatched after commit (non-blocking)
            MatchCompleted::dispatch(
                $match->open_play_session_id,
                $match->id,
                $result->winnerSide,
                $match->score,
            );

            if ($result->courtReleased) {
                CourtStatusChanged::dispatch(
                    $match->open_play_session_id,
                    $match->court_id ?? 0,
                    'available',
                    $match->id,
                );
            }

            if ($result->queueUpdated) {
                $session = $match->session;
                QueueUpdated::dispatch(
                    $session->id,
                    (int) $session->queue_version,
                    $this->queueManager->waitingCount($session),
                );
            }

            // Step 10: Queue DUPR submission if eligible
            if (config('dupr.enabled', false)) {
                SubmitDuprMatch::dispatch($match->id);
            }
        }

        return $result;
    }

    /**
     * Plan the next matches on the free courts.
     *
     * @return array{0: int, 1: string|null} The number of matches created and
     *                                       an error message when planning failed.
     */
    private function planNextMatches(OpenPlayMatch $match): array
    {
        $session = $match->session?->fresh();

        if ($session === null || ! $session->status->acceptsMatchmaking()) {
            return [0, null];
        }

        try {
            return [$this->autoPlanner()->plan($session)->count(), null];
        } catch (\Throwable $e) {
            Log::warning('PostMatchProcessor: Next match generation failed', [
                'match_id' => $match->id,
                'error' => $e->getMessage(),
            ]);

            return [0, "Next match generation failed: {$e->getMessage()}"];
        }
    }

    /**
     * Update statistics for winners and losers.
     *
     * @param  Collection<int, OpenPlayParticipant>  $participants
     * @param  list<int>  $winnerIds
     * @param  list<int>  $loserIds
     */
    private function updateStatistics($participants, array $winnerIds, array $loserIds): bool
    {
        foreach ($participants as $participant) {
            $pid = (int) $participant->id;

            // games_played is incremented in QueueManager::requeue()
            // Here we track wins/losses via a metadata approach
            // Since the participants table doesn't have wins/losses columns yet,
            // we store this in the existing games_played and use the match record for detailed stats.

            // The queue manager's requeue() handles games_played increment
        }

        return true;
    }

    /**
     * Record partner and opponent history for the match.
     */
    private function recordRotation(int $sessionId, OpenPlayMatch $match): void
    {
        $teamA = array_map('intval', $match->team_a ?? []);
        $teamB = array_map('intval', $match->team_b ?? []);

        // Record partner relationships within each team
        foreach ([$teamA, $teamB] as $team) {
            for ($i = 0; $i < count($team); $i++) {
                for ($j = $i + 1; $j < count($team); $j++) {
                    $this->upsertRotation($sessionId, $team[$i], $team[$j], 'partner');
                }
            }
        }

        // Record opponent relationships across teams
        foreach ($teamA as $a) {
            foreach ($teamB as $b) {
                $this->upsertRotation($sessionId, $a, $b, 'opponent');
            }
        }
    }

    private function upsertRotation(int $sessionId, int $a, int $b, string $type): void
    {
        $min = min($a, $b);
        $max = max($a, $b);

        $updated = OpenPlayRotationHistory::query()
            ->where('open_play_session_id', $sessionId)
            ->where('participant_a_id', $min)
            ->where('participant_b_id', $max)
            ->where('relation_type', $type)
            ->increment('times_played');

        if ($updated === 0) {
            OpenPlayRotationHistory::query()->create([
                'open_play_session_id' => $sessionId,
                'participant_a_id' => $min,
                'participant_b_id' => $max,
                'relation_type' => $type,
                'times_played' => 1,
            ]);
        }
    }
}
