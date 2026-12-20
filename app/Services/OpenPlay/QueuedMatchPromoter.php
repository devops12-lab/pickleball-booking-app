<?php

namespace App\Services\OpenPlay;

use App\Enums\CourtAllocationStatus;
use App\Enums\MatchLifecycleStatus;
use App\Enums\ParticipantState;
use App\Models\OpenPlayCourtAllocation;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use Illuminate\Support\Collection;

/**
 * Moves queued (upcoming) matches onto free courts.
 *
 * An upcoming match has no court yet: the players wait in the Reserved state
 * while the organizer keeps the match in the Up Next list. When a playing match
 * ends, the next upcoming match takes the freed court and the players are
 * called, instead of building a new matchup from the waiting queue.
 *
 * A match the organizer called while every court was busy goes ahead of the
 * older upcoming matches.
 */
class QueuedMatchPromoter
{
    public function __construct(
        private readonly CourtAllocator $courtAllocator,
        private readonly MatchmakingEngine $matchmakingEngine,
    ) {}

    /**
     * Fill every free court with the next queued match.
     *
     * @return Collection<int, OpenPlayMatch> The matches that took a court.
     */
    public function promote(OpenPlaySession $session): Collection
    {
        $freeCourts = OpenPlayCourtAllocation::query()
            ->where('open_play_session_id', $session->id)
            ->where('status', CourtAllocationStatus::Available->value)
            ->orderBy('court_id')
            ->get();

        if ($freeCourts->isEmpty()) {
            return collect();
        }

        $promoted = collect();

        foreach ($this->queuedMatches($session) as $match) {
            if ($freeCourts->isEmpty()) {
                break;
            }

            $allocation = $this->courtAllocator->reserveCourt(
                $session,
                (int) $freeCourts->shift()->court_id,
            );

            $this->courtAllocator->assignCourt($allocation, $match);
            $this->matchmakingEngine->confirmReservation($match->fresh() ?? $match);

            $promoted->push($match->fresh() ?? $match);
        }

        return $promoted->values();
    }

    /**
     * Upcoming matches in the order the organizer queued them.
     *
     * @return Collection<int, OpenPlayMatch>
     */
    private function queuedMatches(OpenPlaySession $session): Collection
    {
        $heldMatchIds = OpenPlayCourtAllocation::query()
            ->where('open_play_session_id', $session->id)
            ->whereNotNull('current_match_id')
            ->pluck('current_match_id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        return OpenPlayMatch::query()
            ->where('open_play_session_id', $session->id)
            ->whereIn('status', [
                MatchLifecycleStatus::Generated->value,
                MatchLifecycleStatus::Reserved->value,
            ])
            ->whereNull('court_id')
            ->whereNotIn('id', $heldMatchIds)
            // A match the organizer called while every court was busy goes first.
            ->orderByRaw('case when queued_next_at is null then 1 else 0 end')
            ->orderBy('queued_next_at')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->filter(fn (OpenPlayMatch $match): bool => $this->playersAreReady($session, $match))
            ->values();
    }

    /**
     * A queued match can take a court only while all of its players are Reserved.
     */
    private function playersAreReady(OpenPlaySession $session, OpenPlayMatch $match): bool
    {
        $playerIds = $match->allPlayerIds();

        if ($playerIds === []) {
            return false;
        }

        $reserved = OpenPlayParticipant::query()
            ->where('open_play_session_id', $session->id)
            ->whereIn('id', $playerIds)
            ->where('participant_state', ParticipantState::Reserved->value)
            ->count();

        return $reserved === count($playerIds);
    }
}
