<?php

namespace App\Services\OpenPlay;

use App\Enums\CourtAllocationStatus;
use App\Enums\MatchLifecycleStatus;
use App\Models\OpenPlayCourtAllocation;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlaySession;
use App\Services\UmpireAssignmentManager;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Manages court allocation for Open Play sessions with transactional locking.
 */
class CourtAllocator
{
    /**
     * Initialize court allocations for all courts in a session.
     */
    public function initializeCourts(OpenPlaySession $session): void
    {
        $session->loadMissing(['courts', 'court']);

        // A session can play on its main court plus any extra attached courts.
        $courts = $session->courts
            ->concat($session->court === null ? [] : [$session->court])
            ->unique('id')
            ->values();

        foreach ($courts as $court) {
            OpenPlayCourtAllocation::query()->firstOrCreate(
                [
                    'open_play_session_id' => $session->id,
                    'court_id' => $court->id,
                ],
                [
                    'status' => CourtAllocationStatus::Available,
                    'version' => 1,
                ],
            );
        }
    }

    /**
     * Reserve the first available court using row-level locking.
     *
     * @param  list<int>|null  $courtIds  Only these courts, such as a skill group's.
     *
     * @throws RuntimeException When no courts are available.
     */
    public function reserveCourt(OpenPlaySession $session, ?int $preferredCourtId = null, ?array $courtIds = null): OpenPlayCourtAllocation
    {
        return DB::transaction(function () use ($session, $preferredCourtId, $courtIds): OpenPlayCourtAllocation {
            $query = OpenPlayCourtAllocation::query()
                ->where('open_play_session_id', $session->id)
                ->where('status', CourtAllocationStatus::Available)
                ->when($courtIds !== null, fn ($query) => $query->whereIn('court_id', $courtIds))
                ->lockForUpdate();

            if ($preferredCourtId !== null) {
                $preferred = (clone $query)->where('court_id', $preferredCourtId)->first();
                if ($preferred !== null) {
                    return $this->markReserved($preferred);
                }
            }

            $allocation = $query->first();

            if ($allocation === null) {
                throw new RuntimeException($courtIds === null
                    ? 'Every court in this session is busy. Finish a match first.'
                    : 'Every court for this group is busy. Finish one of its matches first.');
            }

            return $this->markReserved($allocation);
        });
    }

    /**
     * Assign a reserved court to a match.
     */
    public function assignCourt(OpenPlayCourtAllocation $allocation, OpenPlayMatch $match): void
    {
        DB::transaction(function () use ($allocation, $match): void {
            $locked = OpenPlayCourtAllocation::query()->lockForUpdate()->findOrFail($allocation->id);

            $locked->transitionTo(CourtAllocationStatus::Assigned);
            $locked->current_match_id = $match->id;
            $locked->assigned_at = Carbon::now();
            $locked->save();

            // Also update the match with the court assignment and 1-based court tier,
            // counted within the skill group's own courts.
            $groupCourts = app(SkillGroups::class)->courtsFor($match);
            $orderedCourtIds = OpenPlayCourtAllocation::query()
                ->where('open_play_session_id', $locked->open_play_session_id)
                ->when($groupCourts !== null, fn ($query) => $query->whereIn('court_id', $groupCourts))
                ->orderBy('court_id')
                ->pluck('court_id')
                ->map(fn ($id): int => (int) $id)
                ->values()
                ->all();
            $tierIndex = array_search((int) $locked->court_id, $orderedCourtIds, true);

            $previousCourtId = $match->court_id === null ? null : (int) $match->court_id;
            $match->court_id = $locked->court_id;
            if ($tierIndex !== false) {
                $match->court_tier = $tierIndex + 1;
            }
            $match->save();

            // Transition to InPlay
            $locked->transitionTo(CourtAllocationStatus::InPlay);

            app(UmpireAssignmentManager::class)->matchPlaced($locked, $match, $previousCourtId);
        });
    }

    /**
     * Release a court after a match completes or is cancelled.
     */
    public function releaseCourt(OpenPlayCourtAllocation $allocation): void
    {
        DB::transaction(function () use ($allocation): void {
            $locked = OpenPlayCourtAllocation::query()->lockForUpdate()->findOrFail($allocation->id);

            if ($locked->status === CourtAllocationStatus::InPlay) {
                $locked->transitionTo(CourtAllocationStatus::Transitioning);
            }

            $locked->transitionTo(CourtAllocationStatus::Available);
            $locked->current_match_id = null;
            $locked->released_at = Carbon::now();
            $locked->increment('version');

            // The host paused or closed this court while the match was on.
            if ($locked->hold_status !== null) {
                $locked->transitionTo($locked->hold_status);
            }

            $locked->save();
        });
    }

    /**
     * Get all court allocations with their current status for the dashboard.
     *
     * @return Collection<int, OpenPlayCourtAllocation>
     */
    public function getCourtStatus(OpenPlaySession $session): Collection
    {
        return OpenPlayCourtAllocation::query()
            ->where('open_play_session_id', $session->id)
            ->with(['court', 'currentMatch'])
            // Courts keep their place on screen when a status changes.
            ->orderBy('id')
            ->get();
    }

    /**
     * Count available courts for a session.
     *
     * @param  list<int>|null  $courtIds
     */
    public function availableCourtCount(OpenPlaySession $session, ?array $courtIds = null): int
    {
        return OpenPlayCourtAllocation::query()
            ->where('open_play_session_id', $session->id)
            ->when($courtIds !== null, fn ($query) => $query->whereIn('court_id', $courtIds))
            ->where('status', CourtAllocationStatus::Available)
            ->count();
    }

    /**
     * Peek the next available court allocation without reserving it.
     *
     * @param  list<int>|null  $courtIds
     */
    public function nextAvailableCourt(OpenPlaySession $session, ?int $preferredCourtId = null, ?array $courtIds = null): ?OpenPlayCourtAllocation
    {
        $query = OpenPlayCourtAllocation::query()
            ->where('open_play_session_id', $session->id)
            ->when($courtIds !== null, fn ($query) => $query->whereIn('court_id', $courtIds))
            ->where('status', CourtAllocationStatus::Available);

        if ($preferredCourtId !== null) {
            $preferred = (clone $query)->where('court_id', $preferredCourtId)->first();
            if ($preferred !== null) {
                return $preferred;
            }
        }

        return $query->orderBy('court_id')->first();
    }

    /**
     * Find the allocation for a specific court in a session.
     */
    public function findAllocation(OpenPlaySession $session, int $courtId): ?OpenPlayCourtAllocation
    {
        return OpenPlayCourtAllocation::query()
            ->where('open_play_session_id', $session->id)
            ->where('court_id', $courtId)
            ->first();
    }

    /**
     * Find the allocation currently assigned to a match.
     */
    public function findByMatch(OpenPlayMatch $match): ?OpenPlayCourtAllocation
    {
        return OpenPlayCourtAllocation::query()
            ->where('open_play_session_id', $match->open_play_session_id)
            ->where('current_match_id', $match->id)
            ->first();
    }

    /**
     * Pause or close a court, or open it again with Available.
     *
     * A match already on the court plays on, and the court stops after it. Matches
     * waiting for this court become free to take another one.
     */
    public function hold(OpenPlayCourtAllocation $allocation, CourtAllocationStatus $status, ?string $reason = null): OpenPlayCourtAllocation
    {
        return DB::transaction(function () use ($allocation, $status, $reason): OpenPlayCourtAllocation {
            $locked = OpenPlayCourtAllocation::query()->lockForUpdate()->findOrFail($allocation->id);
            $isFree = $locked->status === CourtAllocationStatus::Available || $locked->status->isHeld();

            if ($isFree && $locked->status !== $status) {
                $locked->transitionTo($status);
            }

            $locked->hold_status = $status->isHeld() ? $status : null;
            $locked->hold_reason = $status->isHeld() ? $reason : null;
            $locked->save();

            if ($status->isHeld()) {
                OpenPlayMatch::query()
                    ->where('open_play_session_id', $locked->open_play_session_id)
                    ->where('court_id', $locked->court_id)
                    ->whereIn('status', [
                        MatchLifecycleStatus::Proposed->value,
                        MatchLifecycleStatus::Generated->value,
                        MatchLifecycleStatus::Reserved->value,
                    ])
                    ->when($locked->current_match_id !== null, fn ($query) => $query->whereKeyNot($locked->current_match_id))
                    ->update(['court_id' => null]);
            }

            return $locked;
        });
    }

    private function markReserved(OpenPlayCourtAllocation $allocation): OpenPlayCourtAllocation
    {
        $allocation->transitionTo(CourtAllocationStatus::Reserved);
        $allocation->reserved_at = Carbon::now();
        $allocation->save();

        return $allocation;
    }
}
