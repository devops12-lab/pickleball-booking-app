<?php

namespace App\Support\OpenPlay;

use App\Models\OpenPlaySession;

/**
 * Counts wins and losses per participant from the completed matches of a session.
 *
 * Shared by the standings board and by the queue order, so both use one rule.
 */
final class StandingsTally
{
    /**
     * @return array{wins: array<int, int>, losses: array<int, int>}
     */
    public static function forSession(OpenPlaySession $session): array
    {
        $wins = [];
        $losses = [];

        $completedMatches = $session->matches()
            ->where('status', 'completed')
            ->get();

        foreach ($completedMatches as $match) {
            $winnerIds = $match->winner_side === 0
                ? ($match->team_a ?? [])
                : ($match->team_b ?? []);

            $loserIds = $match->winner_side === 0
                ? ($match->team_b ?? [])
                : ($match->team_a ?? []);

            foreach ($winnerIds as $id) {
                $wins[(int) $id] = ($wins[(int) $id] ?? 0) + 1;
            }

            foreach ($loserIds as $id) {
                $losses[(int) $id] = ($losses[(int) $id] ?? 0) + 1;
            }
        }

        return ['wins' => $wins, 'losses' => $losses];
    }
}
