<?php

namespace App\Services\OpenPlay\Strategies;

use App\Contracts\OpenPlay\MatchmakingStrategy;
use App\Models\OpenPlayGroup;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Services\OpenPlay\FixedPairs;
use App\Support\OpenPlay\Matchup;
use Illuminate\Support\Collection;

/**
 * First In, First Out (FIFO) Matchmaking.
 *
 * Strictly prioritizes players who have waited the longest in the queue
 * (`queue_since` ascending, breaking ties by participant ID).
 */
class FifoStrategy implements MatchmakingStrategy
{
    public function generateMatchups(
        OpenPlaySession $session,
        Collection $rankedQueue,
        int $availableCourts,
        ?OpenPlayGroup $group = null,
    ): Collection {
        $matchups = collect();
        $playMode = $session->play_mode ?? 'doubles';
        $teamSize = $playMode === 'singles' ? 1 : 2;

        $ordered = $rankedQueue
            ->sortBy([
                fn (OpenPlayParticipant $p): int => $p->queue_since?->getTimestamp() ?? 0,
                fn (OpenPlayParticipant $p): int => (int) $p->id,
            ])
            ->values();

        $teams = FixedPairs::applies($session)
            ? FixedPairs::inLine($session, $ordered)
            : $ordered->map(fn (OpenPlayParticipant $p): int => (int) $p->id)->chunk($teamSize)->map->values()->map->all()->all();

        foreach (array_slice(array_chunk($teams, 2), 0, max(0, $availableCourts)) as $sides) {
            if (count($sides) === 2 && count($sides[1]) === $teamSize) {
                $matchups->push(new Matchup(teamA: $sides[0], teamB: $sides[1], score: 1.0));
            }
        }

        return $matchups;
    }
}
