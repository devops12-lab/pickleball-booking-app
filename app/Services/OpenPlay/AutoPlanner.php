<?php

namespace App\Services\OpenPlay;

use App\Enums\AutomationMode;
use App\Enums\CompetitionStage;
use App\Enums\MatchLifecycleStatus;
use App\Models\OpenPlayGroup;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlayScheduleMatch;
use App\Models\OpenPlaySession;
use App\Services\Sync\OfflineHoldService;
use App\Support\OpenPlay\Matchup;
use App\Support\OpenPlay\RetriesTransactions;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Context;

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

    private function skillGroups(): SkillGroups
    {
        return app(SkillGroups::class);
    }

    private function roundSchedules(): RoundSchedules
    {
        return app(RoundSchedules::class);
    }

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
                throw new \RuntimeException('This suggested match was already handled. Refresh to see the latest list.');
            }

            $session = OpenPlaySession::query()->lockForUpdate()->findOrFail($lockedMatch->open_play_session_id);
            $this->courtAllocator->initializeCourts($session);

            $preferredCourt = $courtId ?? $lockedMatch->court_id;
            $allocation = $this->courtAllocator->reserveCourt($session, $preferredCourt, $this->skillGroups()->courtsFor($lockedMatch));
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

            // One device runs this session offline: only its own online requests plan
            // matches. Never another device's, and never a replay of its offline steps,
            // which name their matches exactly.
            $hold = app(OfflineHoldService::class)->current(OfflineHoldService::typeOf($locked), (int) $locked->id);
            if ($hold !== null && (Context::hasHidden('sync_replay') || (string) request()->header('X-Device-Id', '') !== $hold->device_id)) {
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

            $this->skillGroups()->settle($locked);
            $groups = $this->skillGroups()->of($locked);

            // Each skill group fills its own courts from its own line.
            foreach ($groups->isEmpty() ? [null] : $groups as $group) {
                if ($group === null || ($group->auto_match && $group->competitionStage() === CompetitionStage::Qualifying)) {
                    $planned = $this->planLine($locked, $mode, $group);
                    $created = $created->concat($planned);

                    // Nobody left to match can mean this line's games are done.
                    if ($planned->isEmpty() && $mode === AutomationMode::FullAuto) {
                        app(AutoBracket::class)->finishGames($locked, $group, nothingPlanned: true);
                    }
                }
            }

            return $this->finish($locked, $created);
        });
    }

    /**
     * Fill the free courts of one line: the whole session's, or one skill group's.
     *
     * @return Collection<int, OpenPlayMatch>
     */
    private function planLine(OpenPlaySession $session, AutomationMode $mode, ?OpenPlayGroup $group): Collection
    {
        $created = collect();
        $courtIds = $group?->courtIds();
        $availableCourts = $this->courtAllocator->availableCourtCount($session, $courtIds);

        // In Semi-Auto mode, avoid stacking duplicate proposals on the same free courts.
        if ($mode === AutomationMode::SemiAuto && $availableCourts > 0) {
            $availableCourts -= OpenPlayMatch::query()
                ->where('open_play_session_id', $session->id)
                ->where('status', MatchLifecycleStatus::Proposed->value)
                ->when($group !== null, fn ($query) => $query->where('open_play_group_id', $group->id))
                ->count();
        }

        if ($availableCourts <= 0) {
            return $created;
        }

        // A line with a schedule plays the schedule, not the queue.
        $schedule = $this->roundSchedules()->active($session, $group);

        if ($schedule !== null) {
            return $this->roundSchedules()->ready($schedule, $availableCourts)
                ->map(fn (OpenPlayScheduleMatch $slot): OpenPlayMatch => $this->placeSlot($session, $slot, $group, $mode === AutomationMode::SemiAuto));
        }

        $needed = ($session->play_mode ?? 'doubles') === 'singles' ? 2 : 4;

        if ($this->queueManager->rankQueue($session, $group)->count() < $needed) {
            return $created;
        }

        $this->queueManager->recalculateAllScores($session);
        $this->queueManager->syncQueuePositions($session);

        foreach ($this->matchmakingEngine->generateMatchups($session, $availableCourts, $group) as $matchup) {
            if ($mode === AutomationMode::SemiAuto) {
                $freeCourt = $this->courtAllocator->nextAvailableCourt($session, $matchup->courtId, $courtIds);
                $created->push($this->matchmakingEngine->proposeMatchup($session, $matchup, $freeCourt?->court_id, $group?->id)->fresh());

                continue;
            }

            $allocation = $this->courtAllocator->reserveCourt($session, $matchup->courtId, $courtIds);
            $match = $this->matchmakingEngine->reserveMatchup($session, $matchup, $allocation->court_id, $group?->id);
            $this->courtAllocator->assignCourt($allocation, $match);

            // Call the players right away so they know their court and match.
            $this->matchmakingEngine->confirmReservation($match);

            $created->push($match->fresh());
        }

        return $created;
    }

    /**
     * Give a planned match its official match on a free court.
     */
    private function placeSlot(OpenPlaySession $session, OpenPlayScheduleMatch $slot, ?OpenPlayGroup $group, bool $isProposal = false): OpenPlayMatch
    {
        $matchup = new Matchup(teamA: array_map('intval', $slot->team_a), teamB: array_map('intval', $slot->team_b), courtId: $slot->court_id);
        $courtIds = $group?->courtIds();

        if ($isProposal) {
            $court = $this->courtAllocator->nextAvailableCourt($session, $slot->court_id, $courtIds);
            $match = $this->matchmakingEngine->proposeMatchup($session, $matchup, $court?->court_id, $group?->id);
        } else {
            $allocation = $this->courtAllocator->reserveCourt($session, $slot->court_id, $courtIds);
            $match = $this->matchmakingEngine->reserveMatchup($session, $matchup, $allocation->court_id, $group?->id);
        }

        $match->update(['round_number' => $slot->round_number]);
        $slot->update(['open_play_match_id' => $match->id, 'skipped_at' => null]);

        if (! $isProposal) {
            $this->courtAllocator->assignCourt($allocation, $match);
            $this->matchmakingEngine->confirmReservation($match);
        }

        return $match->fresh();
    }

    /**
     * Put one planned match on court now, ahead of its turn.
     *
     * @throws \RuntimeException When its players or every court are busy.
     */
    public function playSlot(OpenPlaySession $session, OpenPlayScheduleMatch $slot): OpenPlayMatch
    {
        return $this->transaction(function () use ($session, $slot): OpenPlayMatch {
            $locked = OpenPlaySession::query()->lockForUpdate()->findOrFail($session->id);

            if (! $locked->status->acceptsMatchmaking()) {
                throw new \RuntimeException('Start or resume the session first.');
            }

            $current = OpenPlayScheduleMatch::query()->with(['match', 'schedule.group.courts'])->findOrFail($slot->id);

            if ($current->state() !== 'planned') {
                throw new \RuntimeException('That match already started or was skipped. Refresh to see the latest schedule.');
            }

            $missing = $this->roundSchedules()->missing($current->schedule, $current, $this->roundSchedules()->people($current->schedule));

            if ($missing !== ['gone' => [], 'away' => []]) {
                throw new \RuntimeException('Not everyone in that match is here. Check them in, or rebuild the schedule without them.');
            }

            $this->courtAllocator->initializeCourts($locked);
            $match = $this->placeSlot($locked, $current, $current->schedule->group);
            $this->finish($locked, collect([$match]));

            return $match;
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
