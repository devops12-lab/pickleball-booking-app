<?php

namespace App\Services\OpenPlay\Strategies;

use App\Models\OpenPlayGroup;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Services\OpenPlay\FixedPairs;
use App\Support\OpenPlay\Matchup;
use Illuminate\Support\Collection;

/**
 * Winners vs. Winners: winners from different courts face each other.
 * Losers also continue playing against other losers. No permanent elimination.
 */
class WinnersVsWinnersStrategy extends FairQueueStrategy
{
    public function generateMatchups(
        OpenPlaySession $session,
        Collection $rankedQueue,
        int $availableCourts,
        ?OpenPlayGroup $group = null,
    ): Collection {
        $matchups = collect();
        $usedPlayerIds = [];
        $playMode = $session->play_mode ?? 'doubles';

        // Find recent completed matches that haven't been paired yet for W-vs-W
        $recentCompleted = OpenPlayMatch::query()
            ->where('open_play_session_id', $session->id)
            ->where('status', 'completed')
            ->when($group !== null, fn ($query) => $query->where('open_play_group_id', $group->id))
            ->whereNotNull('winner_side')
            ->orderByDesc('ended_at')
            ->limit($availableCourts * 2)
            ->get();

        $teamSize = $playMode === 'singles' ? 1 : 2;
        $waitingIds = $rankedQueue->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $pairs = FixedPairs::applies($session) ? FixedPairs::inLine($session, $rankedQueue) : null;
        $canPlayTogether = function (array $team) use ($teamSize, $waitingIds, $pairs): bool {
            sort($team);

            return count($team) === $teamSize
                && array_diff($team, $waitingIds) === []
                && ($pairs === null || in_array($team, $pairs, true));
        };

        // Separate eligible waiting winners and losers from recent matches
        $winnerTeams = [];
        $loserTeams = [];

        foreach ($recentCompleted as $match) {
            $winners = array_map('intval', ($match->winner_side === 0 ? $match->team_a : $match->team_b) ?? []);
            $losers = array_map('intval', ($match->winner_side === 0 ? $match->team_b : $match->team_a) ?? []);

            if ($canPlayTogether($winners)) {
                $winnerTeams[] = $winners;
            }
            if ($canPlayTogether($losers)) {
                $loserTeams[] = $losers;
            }
        }

        // Create winner-vs-winner matchups
        while (count($winnerTeams) >= 2 && $matchups->count() < $availableCourts) {
            $teamA = array_shift($winnerTeams);
            $teamB = array_shift($winnerTeams);

            if (! $this->hasOverlap($teamA, $teamB, $usedPlayerIds)) {
                $matchups->push(new Matchup(
                    teamA: $teamA,
                    teamB: $teamB,
                    score: 1.5,
                ));
                $usedPlayerIds = array_merge($usedPlayerIds, $teamA, $teamB);
            }
        }

        // Create loser-vs-loser matchups
        while (count($loserTeams) >= 2 && $matchups->count() < $availableCourts) {
            $teamA = array_shift($loserTeams);
            $teamB = array_shift($loserTeams);

            if (! $this->hasOverlap($teamA, $teamB, $usedPlayerIds)) {
                $matchups->push(new Matchup(
                    teamA: $teamA,
                    teamB: $teamB,
                    score: 1.0,
                ));
                $usedPlayerIds = array_merge($usedPlayerIds, $teamA, $teamB);
            }
        }

        // Fill remaining courts with standard fair queue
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

        // Check for duplicate players within teams
        if (count($allIds) !== count(array_unique($allIds))) {
            return true;
        }

        // Check if any player is already used
        return count(array_intersect($allIds, $usedIds)) > 0;
    }
}
