<?php

namespace App\Services\OpenPlay;

use App\Enums\AutomationMode;
use App\Enums\CompetitionStage;
use App\Enums\MatchLifecycleStatus;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlaySession;
use App\Support\OpenPlay\RetriesTransactions;
use Illuminate\Support\Collection;

/**
 * Plans matches automatically for every free court in a live session.
 *
 * Called when a session starts, when a player checks in, when a match ends,
 * and from the organizer "Auto Plan" action. Uses a lock on the session row
 * so two requests cannot fill the same court twice.
 *
 * Queued (upcoming) matches always take a free court before a new matchup is
 * built from the waiting queue. New matchups are generated only when the
 * upcoming list is empty.
 */
class AutoPlanner
{
    use RetriesTransactions;

    public function __construct(
        private readonly MatchmakingEngine $matchmakingEngine,
        private readonly CourtAllocator $courtAllocator,
        private readonly QueueManager $queueManager,
        private readonly QueuedMatchPromoter $queuedMatchPromoter,
        private readonly ?AutomationLogger $automationLogger = null,
    ) {}

    private function automationLogger(): AutomationLogger
    {
        return $this->automationLogger ?? app(AutomationLogger::class);
    }

    /**
     * Approve a Semi-Automatic recommendation, reserve a court, and call the players.
     */
    public function approveProposal(OpenPlayMatch $match, ?int $courtId = null, ?int $actorId = null): OpenPlayMatch
    {
        return $this->transaction(function () use ($match, $courtId, $actorId): OpenPlayMatch {
            $lockedMatch = OpenPlayMatch::query()->lockForUpdate()->findOrFail($match->id);

            if ($lockedMatch->status !== MatchLifecycleStatus::Proposed) {
                throw new \RuntimeException('Only proposed recommendations can be approved.');
            }

            $session = OpenPlaySession::query()->lockForUpdate()->findOrFail($lockedMatch->open_play_session_id);
            $this->courtAllocator->initializeCourts($session);

            $preferredCourt = $courtId ?? $lockedMatch->court_id;
            $allocation = $this->courtAllocator->reserveCourt($session, $preferredCourt);
            $this->courtAllocator->assignCourt($allocation, $lockedMatch);
            $this->matchmakingEngine->confirmReservation($lockedMatch);

            $this->queueManager->syncQueuePositions($session);
            $this->queueManager->bumpVersion($session);

            $this->automationLogger()->record(
                $session,
                'proposal_approved',
                $actorId,
                [
                    'match_id' => $lockedMatch->id,
                    'court_id' => $allocation->court_id,
                    'team_a' => $lockedMatch->team_a,
                    'team_b' => $lockedMatch->team_b,
                ],
            );

            return $lockedMatch->fresh();
        });
    }

    /**
     * Promote upcoming matches and generate matches for the remaining courts.
     *
     * @return Collection<int, OpenPlayMatch>
     */
    public function plan(OpenPlaySession $session): Collection
    {
        return $this->transaction(function () use ($session): Collection {
            $locked = OpenPlaySession::query()->lockForUpdate()->findOrFail($session->id);

            if (! $locked->status->acceptsMatchmaking()) {
                return collect();
            }

            // Respect automation pause, Manual mode, and non-qualifying stages.
            if ($locked->automation_paused) {
                return collect();
            }

            $mode = $locked->automationMode();
            if ($mode === AutomationMode::Manual) {
                return collect();
            }

            $stage = $locked->competitionStage();
            if (! in_array($stage, [CompetitionStage::Qualifying], true)) {
                return collect();
            }

            $this->courtAllocator->initializeCourts($locked);
            $this->queueManager->syncLegacyStates($locked);

            // Upcoming matches replace the matches that just ended (Full-Auto only).
            $created = $mode === AutomationMode::FullAuto
                ? $this->queuedMatchPromoter->promote($locked)
                : collect();

            $availableCourts = $this->courtAllocator->availableCourtCount($locked);

            if ($availableCourts === 0) {
                return $this->finish($locked, $created);
            }

            // In Semi-Auto mode, avoid stacking duplicate proposals on the same free courts.
            if ($mode === AutomationMode::SemiAuto) {
                $existingProposals = OpenPlayMatch::query()
                    ->where('open_play_session_id', $locked->id)
                    ->where('status', 'proposed')
                    ->count();
                $availableCourts = max(0, $availableCourts - $existingProposals);
                if ($availableCourts === 0) {
                    return $this->finish($locked, $created);
                }
            }

            $needed = ($locked->play_mode ?? 'doubles') === 'singles' ? 2 : 4;

            if ($this->queueManager->rankQueue($locked)->count() < $needed) {
                return $this->finish($locked, $created);
            }

            $this->queueManager->recalculateAllScores($locked);
            $this->queueManager->syncQueuePositions($locked);

            $matchups = $this->matchmakingEngine->generateMatchups($locked, $availableCourts);

            foreach ($matchups as $matchup) {
                if ($mode === AutomationMode::SemiAuto) {
                    $freeCourt = $this->courtAllocator->nextAvailableCourt($locked, $matchup->courtId);
                    $proposal = $this->matchmakingEngine->proposeMatchup(
                        $locked,
                        $matchup,
                        $freeCourt?->court_id,
                    );
                    $created->push($proposal->fresh());

                    continue;
                }

                $allocation = $this->courtAllocator->reserveCourt($locked, $matchup->courtId);
                $match = $this->matchmakingEngine->reserveMatchup($locked, $matchup, $allocation->court_id);
                $this->courtAllocator->assignCourt($allocation, $match);

                // Call the players right away so they know their court and match.
                $this->matchmakingEngine->confirmReservation($match);

                $created->push($match->fresh());
            }

            return $this->finish($locked, $created);
        });
    }

    /**
     * Refresh the queue board when the plan changed anything.
     *
     * @param  Collection<int, OpenPlayMatch>  $created
     * @return Collection<int, OpenPlayMatch>
     */
    private function finish(OpenPlaySession $session, Collection $created): Collection
    {
        if ($created->isEmpty()) {
            return $created;
        }

        $this->queueManager->syncQueuePositions($session);
        $this->queueManager->bumpVersion($session);

        return $created;
    }
}
