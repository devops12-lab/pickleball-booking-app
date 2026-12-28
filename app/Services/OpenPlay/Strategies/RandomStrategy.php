<?php

namespace App\Services\OpenPlay\Strategies;

use App\Contracts\OpenPlay\MatchmakingStrategy;
use App\Models\OpenPlayGroup;
use App\Models\OpenPlaySession;
use App\Support\OpenPlay\Matchup;
use Illuminate\Support\Collection;

/**
 * Random Matchmaking with Fairness & Eligibility Guards.
 *
 * Randomly forms valid matches from the eligible waiting pool while still
 * honoring minimum-games-played priority, rest periods, and game caps.
 */
class RandomStrategy implements MatchmakingStrategy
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

        // Group by fewest games played so nobody gets starved, then shuffle within each tier.
        $shuffled = $rankedQueue
            ->groupBy(fn ($p): int => (int) $p->games_played)
            ->sortKeys()
            ->flatMap(fn (Collection $tier): Collection => $tier->shuffle())
            ->values();

        $cursor = 0;
        for ($i = 0; $i < $availableCourts; $i++) {
            $slice = $shuffled->slice($cursor, $playersPerMatch)->values();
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
