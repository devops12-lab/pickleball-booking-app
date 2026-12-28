<?php

namespace App\Services\OpenPlay\Strategies;

use App\Models\OpenPlayCourtAllocation;
use App\Models\OpenPlayGroup;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Support\OpenPlay\Matchup;
use Illuminate\Support\Collection;

/**
 * King of the Court: multiple ranked courts.
 * Winners advance up, losers move down. The highest court is the "king" position.
 */
class KingOfCourtStrategy extends FairQueueStrategy
{
    public function generateMatchups(
        OpenPlaySession $session,
        Collection $rankedQueue,
        int $availableCourts,
        ?OpenPlayGroup $group = null,
    ): Collection {
        $matchups = collect();
        $usedPlayerIds = [];

        // Get courts ordered by tier (highest tier = king court)
        $allocations = OpenPlayCourtAllocation::query()
            ->where('open_play_session_id', $session->id)
            ->where('status', 'available')
            ->join('open_play_matches as m', function ($join) use ($session): void {
                $join->on('open_play_court_allocations.court_id', '=', 'm.court_id')
                    ->where('m.open_play_session_id', '=', $session->id);
            })
            ->select('open_play_court_allocations.*')
            ->distinct()
            ->get();

        // Find completed matches with court tiers
        $recentByTier = OpenPlayMatch::query()
            ->where('open_play_session_id', $session->id)
            ->where('status', 'completed')
            ->when($group !== null, fn ($query) => $query->where('open_play_group_id', $group->id))
            ->whereNotNull('winner_side')
            ->whereNotNull('court_tier')
            ->orderByDesc('ended_at')
            ->get()
            ->groupBy('court_tier');

        $teamSize = ($session->play_mode ?? 'doubles') === 'singles' ? 1 : 2;
        $waitingIds = $rankedQueue->pluck('id')->map(fn ($id): int => (int) $id)->all();

        // Process progression: winners move up, losers move down (only if all players are still waiting)
        $promotions = [];   // Teams moving up
        $demotions = [];    // Teams moving down

        foreach ($recentByTier as $tier => $matches) {
            $latest = $matches->first();
            if ($latest === null) {
                continue;
            }

            $winners = array_map('intval', ($latest->winner_side === 0 ? $latest->team_a : $latest->team_b) ?? []);
            $losers = array_map('intval', ($latest->winner_side === 0 ? $latest->team_b : $latest->team_a) ?? []);

            if (count($winners) === $teamSize && count(array_intersect($winners, $waitingIds)) === $teamSize) {
                $promotions[(int) $tier] = $winners;
            }
            if (count($losers) === $teamSize && count(array_intersect($losers, $waitingIds)) === $teamSize) {
                $demotions[(int) $tier] = $losers;
            }
        }

        // Create matchups based on progression
        $maxTier = count($recentByTier) > 0 ? max(array_keys($recentByTier->all())) : 0;

        for ($tier = $maxTier; $tier >= 0 && $matchups->count() < $availableCourts; $tier--) {
            $teamA = $promotions[$tier] ?? null;
            $teamB = $demotions[$tier + 1] ?? null; // Team demoted from above

            if ($teamA !== null && $teamB !== null) {
                if (! $this->hasOverlap($teamA, $teamB, $usedPlayerIds)) {
                    $matchups->push(new Matchup(
                        teamA: $teamA,
                        teamB: $teamB,
                        score: 1.0 + ($tier * 0.1),
                    ));
                    $usedPlayerIds = array_merge($usedPlayerIds, $teamA, $teamB);
                }
            }
        }

        // Fill remaining courts with queue entries
        $remaining = $availableCourts - $matchups->count();
        if ($remaining > 0) {
            $available = $rankedQueue->reject(
                fn (OpenPlayParticipant $p) => in_array((int) $p->id, $usedPlayerIds, true)
            );

            $fairQueue = parent::generateMatchups($session, $available, $remaining, $group);
            $matchups = $matchups->merge($fairQueue);
        }

        return $matchups;
    }

    /**
     * @param  list<int>  $teamA
     * @param  list<int>  $teamB
     * @param  list<int>  $usedIds
     */
    private function hasOverlap(array $teamA, array $teamB, array $usedIds): bool
    {
        $allIds = array_merge($teamA, $teamB);

        return count($allIds) !== count(array_unique($allIds))
            || count(array_intersect($allIds, $usedIds)) > 0;
    }
}
