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
        $teamSize = $playMode === 'singles' ? 1 : 2;

        // Group by fewest games played so nobody gets starved, then shuffle within each tier.
        $shuffled = $rankedQueue
            ->groupBy(fn ($p): int => (int) $p->games_played)
            ->sortKeys()
            ->flatMap(fn (Collection $tier): Collection => $tier->shuffle())
            ->values();

        $teams = FixedPairs::applies($session)
            ? FixedPairs::inLine($session, $shuffled)
            : $shuffled->map(fn (OpenPlayParticipant $p): int => (int) $p->id)->chunk($teamSize)->map->values()->map->all()->all();

        foreach (array_slice(array_chunk($teams, 2), 0, max(0, $availableCourts)) as $sides) {
            if (count($sides) === 2 && count($sides[1]) === $teamSize) {
                $matchups->push(new Matchup(teamA: $sides[0], teamB: $sides[1], score: 1.0));
            }
        }

        return $matchups;
    }
}
