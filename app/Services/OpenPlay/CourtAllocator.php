<?php

namespace App\Services\OpenPlay;

use App\Enums\CourtAllocationStatus;
use App\Models\OpenPlayCourtAllocation;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlaySession;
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
     * @throws RuntimeException When no courts are available.
     */
    public function reserveCourt(OpenPlaySession $session, ?int $preferredCourtId = null): OpenPlayCourtAllocation
    {
        return DB::transaction(function () use ($session, $preferredCourtId): OpenPlayCourtAllocation {
            $query = OpenPlayCourtAllocation::query()
                ->where('open_play_session_id', $session->id)
                ->where('status', CourtAllocationStatus::Available)
                ->lockForUpdate();

            if ($preferredCourtId !== null) {
                $preferred = (clone $query)->where('court_id', $preferredCourtId)->first();
                if ($preferred !== null) {
                    return $this->markReserved($preferred);
                }
            }

            $allocation = $query->first();

            if ($allocation === null) {
                throw new RuntimeException('No available courts in this session.');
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

            // Also update the match with the court assignment and 1-based court tier
            $orderedCourtIds = OpenPlayCourtAllocation::query()
                ->where('open_play_session_id', $locked->open_play_session_id)
                ->orderBy('court_id')
                ->pluck('court_id')
                ->map(fn ($id): int => (int) $id)
                ->values()
                ->all();
            $tierIndex = array_search((int) $locked->court_id, $orderedCourtIds, true);

            $match->court_id = $locked->court_id;
            if ($tierIndex !== false) {
                $match->court_tier = $tierIndex + 1;
            }
            $match->save();

            // Transition to InPlay
            $locked->transitionTo(CourtAllocationStatus::InPlay);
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
            ->get();
    }

    /**
     * Count available courts for a session.
     */
    public function availableCourtCount(OpenPlaySession $session): int
    {
        return OpenPlayCourtAllocation::query()
            ->where('open_play_session_id', $session->id)
            ->where('status', CourtAllocationStatus::Available)
            ->count();
    }

    /**
     * Peek the next available court allocation without reserving it.
     */
    public function nextAvailableCourt(OpenPlaySession $session, ?int $preferredCourtId = null): ?OpenPlayCourtAllocation
    {
        $query = OpenPlayCourtAllocation::query()
            ->where('open_play_session_id', $session->id)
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
     * Mark a court as under maintenance.
     */
    public function setMaintenance(OpenPlayCourtAllocation $allocation): void
    {
        $allocation->transitionTo(CourtAllocationStatus::Maintenance);
    }

    /**
     * Clear maintenance and return court to available.
     */
    public function clearMaintenance(OpenPlayCourtAllocation $allocation): void
    {
        $allocation->transitionTo(CourtAllocationStatus::Available);
    }

    private function markReserved(OpenPlayCourtAllocation $allocation): OpenPlayCourtAllocation
    {
        $allocation->transitionTo(CourtAllocationStatus::Reserved);
        $allocation->reserved_at = Carbon::now();
        $allocation->save();

        return $allocation;
    }
}
