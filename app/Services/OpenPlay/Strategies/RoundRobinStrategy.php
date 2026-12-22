<?php

namespace App\Services\OpenPlay\Strategies;

use App\Contracts\OpenPlay\MatchmakingStrategy;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlaySession;
use App\Support\OpenPlay\Matchup;
use Illuminate\Support\Collection;

/**
 * Round Robin: pre-generated schedule where every player/team faces every other.
 * Supports fixed teams and rotating partners.
 */
class RoundRobinStrategy implements MatchmakingStrategy
{
    public function generateMatchups(
        OpenPlaySession $session,
        Collection $rankedQueue,
        int $availableCourts,
    ): Collection {
        $matchups = collect();
        $playMode = $session->play_mode ?? 'doubles';
        $teamSize = $playMode === 'singles' ? 1 : 2;

        // Get all present participants (not just waiting — round robin includes all)
        $allPresent = $session->participants()
            ->whereIn('participant_state', ['waiting', 'resting', 'checked_in'])
            ->get();

        if ($allPresent->count() < $teamSize * 2) {
            return $matchups;
        }

        // Get already completed pairings to find what's remaining
        $completedPairs = $this->getCompletedPairings($session);

        // Generate teams
        $teams = $this->buildTeams($allPresent, $teamSize);

        // Find unplayed matchups
        $unplayed = $this->findUnplayedMatchups($teams, $completedPairs);

        // Schedule up to available courts
        $scheduled = 0;
        $usedTeams = [];

        foreach ($unplayed as [$teamA, $teamB]) {
            if ($scheduled >= $availableCourts) {
                break;
            }

            // Don't schedule a team twice in the same round
            $teamAKey = implode('-', $teamA);
            $teamBKey = implode('-', $teamB);

            if (in_array($teamAKey, $usedTeams, true) || in_array($teamBKey, $usedTeams, true)) {
                continue;
            }

            // Only schedule if all players are available (waiting state)
            $allIds = array_merge($teamA, $teamB);
            $waitingIds = $rankedQueue->pluck('id')->map(fn ($id) => (int) $id)->all();

            if (count(array_intersect($allIds, $waitingIds)) === count($allIds)) {
                $matchups->push(new Matchup(
                    teamA: $teamA,
                    teamB: $teamB,
                    score: 1.0,
                ));

                $usedTeams[] = $teamAKey;
                $usedTeams[] = $teamBKey;
                $scheduled++;
            }
        }

        return $matchups;
    }

    /**
     * @return list<string> Sorted pair keys like "1-2 vs 3-4"
     */
    private function getCompletedPairings(OpenPlaySession $session): array
    {
        return OpenPlayMatch::query()
            ->where('open_play_session_id', $session->id)
            ->whereIn('status', [
                'completed',
                'awaiting_confirmation',
                'in_progress',
                'paused',
                'generated',
                'reserved',
                'called',
                'court_assigned',
                'ready',
            ])
            ->get()
            ->map(function (OpenPlayMatch $m): string {
                $a = collect($m->team_a)->sort()->implode('-');
                $b = collect($m->team_b)->sort()->implode('-');

                return $a < $b ? "{$a} vs {$b}" : "{$b} vs {$a}";
            })
            ->unique()
            ->all();
    }

    /**
     * Build teams from participants. For doubles with fixed teams, pairs are formed in order.
     *
     * @return list<list<int>> Each entry is a team of participant IDs.
     */
    private function buildTeams(Collection $participants, int $teamSize): array
    {
        $ids = $participants->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
        $teams = [];

        for ($i = 0; $i + $teamSize - 1 < count($ids); $i += $teamSize) {
            $teams[] = array_slice($ids, $i, $teamSize);
        }

        return $teams;
    }

    /**
     * Find all unplayed team combinations.
     *
     * @param  list<list<int>>  $teams
     * @param  list<string>  $completedPairs
     * @return list<array{0: list<int>, 1: list<int>}>
     */
    private function findUnplayedMatchups(array $teams, array $completedPairs): array
    {
        $unplayed = [];

        for ($i = 0; $i < count($teams); $i++) {
            for ($j = $i + 1; $j < count($teams); $j++) {
                $a = collect($teams[$i])->sort()->implode('-');
                $b = collect($teams[$j])->sort()->implode('-');
                $key = $a < $b ? "{$a} vs {$b}" : "{$b} vs {$a}";

                if (! in_array($key, $completedPairs, true)) {
                    $unplayed[] = [$teams[$i], $teams[$j]];
                }
            }
        }

        return $unplayed;
    }
}
