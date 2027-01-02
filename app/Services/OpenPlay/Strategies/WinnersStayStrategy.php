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
 * Winners Stay rotation: winning team stays on the court, losers return to queue.
 * New challengers are pulled from the top of the fairness-ranked queue.
 */
class WinnersStayStrategy extends FairQueueStrategy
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
        $teamSize = $playMode === 'singles' ? 1 : 2;
        $maxConsecutive = $session->queue_config['max_consecutive_wins'] ?? 3;

        // Check for courts with winners who should stay
        $recentMatches = OpenPlayMatch::query()
            ->where('open_play_session_id', $session->id)
            ->where('status', 'completed')
            ->when($group !== null, fn ($query) => $query->where('open_play_group_id', $group->id))
            ->whereNotNull('winner_side')
            ->orderByDesc('ended_at')
            ->limit($availableCourts)
            ->get();

        $waitingIds = $rankedQueue->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $pairs = FixedPairs::applies($session) ? FixedPairs::inLine($session, $rankedQueue) : null;

        foreach ($recentMatches as $match) {
            if ($matchups->count() >= $availableCourts) {
                break;
            }

            $winnerTeam = $match->winner_side === 0 ? $match->team_a : $match->team_b;
            $winnerIds = array_map('intval', $winnerTeam ?? []);

            // Winners must all still be waiting and not already scheduled on another court
            if (
                count($winnerIds) !== $teamSize
                || count(array_intersect($winnerIds, $waitingIds)) !== count($winnerIds)
                || count(array_intersect($winnerIds, $usedPlayerIds)) > 0
                || ($pairs !== null && ! $this->isPair($winnerIds, $pairs))
            ) {
                continue;
            }

            // Check if winners have exceeded consecutive limit
            $consecutiveWins = $this->countConsecutiveWins($session, $winnerIds);
            if ($maxConsecutive > 0 && $consecutiveWins > 0 && $consecutiveWins % $maxConsecutive === 0) {
                // Winners rotate out — use standard fair queue for this court
                continue;
            }

            // Find challengers from the ranked queue
            $available = $rankedQueue->reject(
                fn (OpenPlayParticipant $p) => in_array((int) $p->id, array_merge($usedPlayerIds, $winnerIds), true)
            );

            if ($available->count() < $teamSize) {
                continue;
            }

            $challengers = $pairs === null
                ? $available->take($teamSize)->pluck('id')->map(fn ($id) => (int) $id)->all()
                : collect($pairs)->first(fn (array $pair): bool => array_intersect($pair, [...$usedPlayerIds, ...$winnerIds]) === []);

            if ($challengers === null) {
                continue;
            }

            $matchups->push(new Matchup(
                teamA: $winnerIds,
                teamB: $challengers,
                courtId: $match->court_id ? (int) $match->court_id : null,
                score: 1.0,
            ));

            $usedPlayerIds = array_merge($usedPlayerIds, $winnerIds, $challengers);
        }

        // Fill remaining courts using standard fair queue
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
     * @param  list<int>  $team
     * @param  list<list<int>>  $pairs
     */
    private function isPair(array $team, array $pairs): bool
    {
        sort($team);

        return in_array($team, $pairs, true);
    }

    /**
     * How many of their own latest matches this team won in a row. Matches on other
     * courts don't end the streak.
     *
     * @param  list<int>  $winnerIds
     */
    private function countConsecutiveWins(OpenPlaySession $session, array $winnerIds): int
    {
        $matches = OpenPlayMatch::query()
            ->where('open_play_session_id', $session->id)
            ->where('status', 'completed')
            ->whereNotNull('winner_side')
            ->orderByDesc('ended_at')
            ->limit(100)
            ->get();

        $count = 0;

        foreach ($matches as $match) {
            $team = $match->winner_side === 0 ? $match->team_a : $match->team_b;
            $matchWinners = array_map('intval', $team ?? []);

            if (array_intersect($winnerIds, array_map('intval', [...($match->team_a ?? []), ...($match->team_b ?? [])])) === []) {
                continue;
            }

            // Check if the same set of winners won this match
            if (count(array_intersect($winnerIds, $matchWinners)) === count($winnerIds)) {
                $count++;
            } else {
                break;
            }
        }

        return $count;
    }
}
