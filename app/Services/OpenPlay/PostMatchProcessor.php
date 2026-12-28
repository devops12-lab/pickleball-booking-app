<?php

namespace App\Services\OpenPlay;

use App\Enums\AutomationMode;
use App\Enums\CompetitionStage;
use App\Enums\MatchLifecycleStatus;
use App\Enums\ParticipantState;
use App\Events\OpenPlay\CourtStatusChanged;
use App\Events\OpenPlay\MatchCompleted;
use App\Events\OpenPlay\QueueUpdated;
use App\Jobs\SubmitDuprMatch;
use App\Models\OpenPlayGroup;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlayRotationHistory;
use App\Support\OpenPlay\PostMatchResult;
use App\Support\OpenPlay\RetriesTransactions;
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
        private readonly ?PlayoffBracketEngine $playoffBracketEngine = null,
        private readonly ?QualificationService $qualificationService = null,
    ) {}

    private function autoPlanner(): AutoPlanner
    {
        return $this->autoPlanner ?? app(AutoPlanner::class);
    }

    private function playoffBracketEngine(): PlayoffBracketEngine
    {
        return $this->playoffBracketEngine ?? app(PlayoffBracketEngine::class);
    }

    private function qualificationService(): QualificationService
    {
        return $this->qualificationService ?? app(QualificationService::class);
    }

    /**
     * Process a completed match through the full pipeline. Pass false for
     * `$planNext` when the caller chooses the next matches itself.
     */
    public function process(OpenPlayMatch $match, int $actorId, bool $planNext = true): PostMatchResult
    {
        $errors = [];
        $isRepeat = false;

        // Steps 1-6: Atomic database transaction
        $result = $this->transaction(function () use ($match, &$errors, &$isRepeat): PostMatchResult {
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

            // Idempotency check: prevent duplicate processing using dedicated processed_at timestamp
            // (independent of `version`, which may be incremented by sync/concurrency edits before completion).
            if ($locked->processed_at !== null) {
                $isRepeat = true;

                return new PostMatchResult(
                    scoreFinalized: true,
                    winnerSide: $locked->winner_side,
                    statsUpdated: true,
                    courtReleased: true,
                    queueUpdated: true,
                    nextMatchesGenerated: 0,
                    errors: [PostMatchResult::ALREADY_PROCESSED],
                );
            }

            // Stamp processed_at and increment version atomically to prevent duplicate processing
            $locked->processed_at = now();
            $locked->version = ((int) $locked->version) + 1;
            $locked->save();

            $session = $locked->session;
            $winnerSide = $locked->winner_side;

            // Step 2: Determine winner and loser teams
            $winnerIds = array_map('intval', $winnerSide === 0 ? ($locked->team_a ?? []) : ($locked->team_b ?? []));
            $loserIds = array_map('intval', $winnerSide === 0 ? ($locked->team_b ?? []) : ($locked->team_a ?? []));
            $allIds = array_merge($winnerIds, $loserIds);

            // Step 3: Load participants (games_played is incremented in QueueManager::requeue())
            $participants = OpenPlayParticipant::query()
                ->where('open_play_session_id', $session->id)
                ->whereIn('id', $allIds)
                ->lockForUpdate()
                ->get();

            $statsUpdated = true;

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
                $errors[] = 'The result is saved, but the court still shows as busy. Refresh the page to check it.';
                Log::warning('PostMatchProcessor: Court release failed', [
                    'match_id' => $locked->id,
                    'error' => $e->getMessage(),
                ]);
            }

            // Step 6: Return players to qualifying queue, or release playoff players from Playing state
            $queueUpdated = false;
            if ($locked->stage !== 'playoff') {
                try {
                    $pairCounts = $this->queueManager->getPairCounts($session, $allIds);
                    $this->queueManager->requeue($participants, $pairCounts['partners'], $pairCounts['opponents']);
                    $queueUpdated = true;
                } catch (\Throwable $e) {
                    $errors[] = 'The result is saved, but the players are not back in line. Check the queue.';
                    Log::warning('PostMatchProcessor: Queue requeue failed', [
                        'match_id' => $locked->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            } else {
                foreach ($participants as $participant) {
                    $participant->games_played = (int) $participant->games_played + 1;
                    $participant->last_played_at = now();
                    if (in_array($participant->participant_state->value, ['playing', 'on_court', 'called', 'reserved'], true)) {
                        $participant->participant_state = ParticipantState::Waiting->value;
                    }
                    $participant->save();
                }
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
            if ($match->stage === 'playoff') {
                try {
                    $this->playoffBracketEngine()->advanceFromCompletedMatch($match->fresh(), $actorId);
                } catch (\Throwable $e) {
                    $errors[] = "The result is saved, but the bracket didn't move on. Open the match under Recent Matches and save the same result again.";
                    Log::warning('PostMatchProcessor: Playoff advancement failed', [
                        'match_id' => $match->id,
                        'error' => $e->getMessage(),
                    ]);
                }
                $nextGenerated = 0;
                $planningError = null;

                // The other groups are still playing their regular games.
                if ($match->open_play_group_id !== null && $planNext) {
                    [$nextGenerated, $planningError] = $this->planNextMatches($match);
                }
            } else {
                $this->finishGroupQualifying($match, $actorId, $errors);

                // Check if qualifying stage has completed and should transition to playoffs
                $sessionFresh = $match->session?->fresh();
                $transitionedToPlayoffs = false;

                if ($sessionFresh !== null && $sessionFresh->competitionStage() === CompetitionStage::Qualifying) {
                    $qStatus = $this->qualificationService()->qualifyingStatus($sessionFresh);
                    if ($qStatus['playoffs_enabled'] && $qStatus['is_qualifying_complete']) {
                        $transitionedToPlayoffs = true;
                        $playoffCfg = is_array($sessionFresh->playoff_config) ? $sessionFresh->playoff_config : [];
                        if ($sessionFresh->automationMode() === AutomationMode::FullAuto && ! empty($playoffCfg['auto_generate'])) {
                            try {
                                $this->qualificationService()->freezeStandings($sessionFresh, $actorId);
                                $this->playoffBracketEngine()->generateBracket($sessionFresh->fresh(), $actorId);
                            } catch (\Throwable $e) {
                                $errors[] = "The result is saved, but the playoffs couldn't be created automatically. Create them from the playoff tab.";
                                Log::warning('PostMatchProcessor: Auto playoff generation failed', [
                                    'session_id' => $sessionFresh->id,
                                    'error' => $e->getMessage(),
                                ]);
                            }
                        } else {
                            $sessionFresh->competition_stage = CompetitionStage::PlayoffPending->value;
                            $sessionFresh->save();
                        }
                    }
                }

                // Step 7: Auto-plan next matches for every free court when still in qualifying
                if (! $transitionedToPlayoffs && $planNext) {
                    [$nextGenerated, $planningError] = $this->planNextMatches($match);
                } else {
                    $nextGenerated = 0;
                    $planningError = null;
                }
            }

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

            // A repeat may finish an advancement that failed the first time, but
            // the result was already announced.
            if ($isRepeat) {
                return $result;
            }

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
                    // A court the host stopped during the match is held now, not free.
                    $match->session->courtAllocations()->where('court_id', $match->court_id)->first()?->status->value ?? 'available',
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
            if (DuprService::isAvailable()) {
                SubmitDuprMatch::dispatch($match->id);
            }
        }

        return $result;
    }

    /**
     * Take one skill group on to its playoffs once its own games are done.
     *
     * @param  list<string>  $errors
     */
    private function finishGroupQualifying(OpenPlayMatch $match, int $actorId, array &$errors): void
    {
        $group = $match->open_play_group_id === null ? null : OpenPlayGroup::query()->find($match->open_play_group_id);
        $session = $match->session?->fresh();

        if ($group === null || $session === null || $group->competitionStage() !== CompetitionStage::Qualifying) {
            return;
        }

        $status = $this->qualificationService()->qualifyingStatus($session, $group);

        if (! $status['playoffs_enabled'] || ! $status['is_qualifying_complete']) {
            return;
        }

        if ($session->automationMode() !== AutomationMode::FullAuto || empty($group->playoff_config['auto_generate'])) {
            $group->update(['competition_stage' => CompetitionStage::PlayoffPending->value]);

            return;
        }

        try {
            $this->playoffBracketEngine()->generateBracket($session, $actorId, group: $group);
        } catch (\Throwable $e) {
            $errors[] = "The result is saved, but the {$group->name} playoffs couldn't be created automatically. Create them from the playoff tab.";
            Log::warning('PostMatchProcessor: Auto group playoff generation failed', [
                'session_id' => $session->id,
                'group_id' => $group->id,
                'error' => $e->getMessage(),
            ]);
        }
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

            return [0, "The result is saved, but the next match couldn't be planned. Add it from Up Next."];
        }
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
