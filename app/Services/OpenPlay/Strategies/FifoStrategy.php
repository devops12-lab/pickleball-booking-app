<?php

namespace App\Services\OpenPlay\Strategies;

use App\Contracts\OpenPlay\MatchmakingStrategy;
use App\Models\OpenPlayGroup;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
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
        $playersPerMatch = $playMode === 'singles' ? 2 : 4;
        $teamSize = intdiv($playersPerMatch, 2);

        $ordered = $rankedQueue
            ->sortBy([
                fn (OpenPlayParticipant $p): int => $p->queue_since?->getTimestamp() ?? 0,
                fn (OpenPlayParticipant $p): int => (int) $p->id,
            ])
            ->values();

        $cursor = 0;
        for ($i = 0; $i < $availableCourts; $i++) {
            $slice = $ordered->slice($cursor, $playersPerMatch)->values();
            if ($slice->count() < $playersPerMatch) {
                break;
            }

            $ids = $slice->pluck('id')->map(fn ($id): int => (int) $id)->all();
            $teamA = array_slice($ids, 0, $teamSize);
            $teamB = array_slice($ids, $teamSize, $teamSize);

            $matchups->push(new Matchup(
                teamA: $teamA,
                teamB: $teamB,
                score: 1.0,
            ));

            $cursor += $playersPerMatch;
        }

        return $matchups;
    }
}
