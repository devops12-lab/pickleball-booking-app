<?php

namespace App\Services\OpenPlay\Strategies;

use App\Contracts\OpenPlay\MatchmakingStrategy;
use App\Models\OpenPlayGroup;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlayRotationHistory;
use App\Models\OpenPlaySession;
use App\Services\OpenPlay\FixedPairs;
use App\Support\OpenPlay\CandidateScore;
use App\Support\OpenPlay\Matchup;
use Illuminate\Support\Collection;

/**
 * Fair Queue Rotation (default format).
 *
 * All players return to the queue after each match. Matchups prioritize
 * fairness based on waiting time, games played, and partner/opponent diversity.
 */
class FairQueueStrategy implements MatchmakingStrategy
{
    public function generateMatchups(
        OpenPlaySession $session,
        Collection $rankedQueue,
        int $availableCourts,
        ?OpenPlayGroup $group = null,
    ): Collection {
        if (FixedPairs::applies($session)) {
            return $this->pairedMatchups($session, $rankedQueue, $availableCourts);
        }

        $matchups = collect();
        $usedPlayerIds = [];
        $playMode = $session->play_mode ?? 'doubles';
        $playersPerMatch = $playMode === 'singles' ? 2 : 4;

        for ($i = 0; $i < $availableCourts; $i++) {
            $available = $rankedQueue->reject(
                fn (OpenPlayParticipant $p) => in_array((int) $p->id, $usedPlayerIds, true)
            );

            if ($available->count() < $playersPerMatch) {
                break;
            }

            // Take top candidates from the ranked queue (bounded search)
            $candidates = $available->take(min(8, $available->count()));

            $bestMatchup = $this->findBestMatchup($session, $candidates, $playMode);

            if ($bestMatchup !== null) {
                $matchups->push($bestMatchup);
                $usedPlayerIds = array_merge($usedPlayerIds, $bestMatchup->allPlayerIds());
            }
        }

        return $matchups;
    }

    /**
     * Fixed partners: the pair that waits longest plays, against the pair among the
     * next few it has met least.
     *
     * @param  Collection<int, OpenPlayParticipant>  $rankedQueue
     * @return Collection<int, Matchup>
     */
    private function pairedMatchups(OpenPlaySession $session, Collection $rankedQueue, int $availableCourts): Collection
    {
        $pairs = FixedPairs::inLine($session, $rankedQueue);
        $history = $this->getRotationHistory($session, array_merge([], ...$pairs));
        $matchups = collect();

        while (count($pairs) >= 2 && $matchups->count() < $availableCourts) {
            $teamA = array_shift($pairs);
            $met = array_map(
                fn (array $pair): int => $this->getTimesPlayed($teamA[0], $pair[0], 'opponent', $history),
                array_slice($pairs, 0, 3),
            );
            [$teamB] = array_splice($pairs, (int) array_search(min($met), $met, true), 1);

            $matchups->push(new Matchup(
                teamA: $teamA,
                teamB: $teamB,
                score: 1.0,
                // Partners always repeat here, so only repeat opponents are worth a note.
                warnings: array_values(array_filter(
                    $this->buildWarnings($teamA, $teamB, $history),
                    fn (array $warning): bool => $warning['type'] === 'opponent',
                )),
            ));
        }

        return $matchups;
    }

    private function findBestMatchup(
        OpenPlaySession $session,
        Collection $candidates,
        string $playMode,
    ): ?Matchup {
        if ($playMode === 'singles') {
            return $this->findBestSinglesMatchup($session, $candidates);
        }

        return $this->findBestDoublesMatchup($session, $candidates);
    }

    private function findBestSinglesMatchup(OpenPlaySession $session, Collection $candidates): ?Matchup
    {
        if ($candidates->count() < 2) {
            return null;
        }

        $ids = $candidates->take(2)->pluck('id')->map(fn ($id) => (int) $id)->all();

        return new Matchup(
            teamA: [$ids[0]],
            teamB: [$ids[1]],
            score: 1.0,
        );
    }

    private function findBestDoublesMatchup(OpenPlaySession $session, Collection $candidates): ?Matchup
    {
        if ($candidates->count() < 4) {
            return null;
        }

        $top = $candidates->take(min(8, $candidates->count()));
        $ids = $top->pluck('id')->map(fn ($id) => (int) $id)->values()->all();

        // Load rotation history for these participants
        $history = $this->getRotationHistory($session, $ids);

        $bestMatchup = null;
        // Repeats push scores below zero in a long session. The best option still
        // plays: a court never waits while enough players are free.
        $bestScore = -INF;

        // Evaluate groups of 4 from the top candidates
        $groups = $this->generateGroups($ids, 4);

        foreach ($groups as $group) {
            // Whoever is first in line always plays next, so fresh partners for
            // others can't keep them waiting.
            if ($group[0] !== $ids[0]) {
                continue;
            }

            // For each group of 4, evaluate 3 possible team splits
            $splits = [
                [[$group[0], $group[1]], [$group[2], $group[3]]],
                [[$group[0], $group[2]], [$group[1], $group[3]]],
                [[$group[0], $group[3]], [$group[1], $group[2]]],
            ];

            foreach ($splits as [$teamA, $teamB]) {
                $candidateScore = $this->evaluateSplit($teamA, $teamB, $history);

                if ($candidateScore->total() > $bestScore) {
                    $bestScore = $candidateScore->total();
                    $warnings = $this->buildWarnings($teamA, $teamB, $history);
                    $bestMatchup = new Matchup(
                        teamA: $teamA,
                        teamB: $teamB,
                        score: $candidateScore->total(),
                        warnings: $warnings,
                    );
                }
            }
        }

        return $bestMatchup;
    }

    /**
     * @param  list<int>  $teamA
     * @param  list<int>  $teamB
     */
    private function evaluateSplit(array $teamA, array $teamB, Collection $history): CandidateScore
    {
        $partnerPenalty = 0.0;
        $opponentPenalty = 0.0;

        // Partner penalty: check if teammates have been partners before
        foreach ([$teamA, $teamB] as $team) {
            if (count($team) === 2) {
                $times = $this->getTimesPlayed($team[0], $team[1], 'partner', $history);
                $partnerPenalty += $times * 0.3;
            }
        }

        // Opponent penalty: check cross-team opponent history
        foreach ($teamA as $a) {
            foreach ($teamB as $b) {
                $times = $this->getTimesPlayed($a, $b, 'opponent', $history);
                $opponentPenalty += $times * 0.15;
            }
        }

        return new CandidateScore(
            skillBalance: 0.5, // Neutral when no ratings
            partnerRepeatPenalty: $partnerPenalty,
            opponentRepeatPenalty: $opponentPenalty,
            fairnessScore: 1.0, // Candidates already come in the session queue order
        );
    }

    private function getTimesPlayed(int $a, int $b, string $type, Collection $history): int
    {
        $min = min($a, $b);
        $max = max($a, $b);

        $record = $history->first(
            fn (OpenPlayRotationHistory $h) => (int) $h->participant_a_id === $min
                && (int) $h->participant_b_id === $max
                && $h->relation_type === $type
        );

        return $record ? (int) $record->times_played : 0;
    }

    /**
     * @param  list<int>  $teamA
     * @param  list<int>  $teamB
     * @return list<array{player_a: int, player_b: int, type: string, times: int}>
     */
    private function buildWarnings(array $teamA, array $teamB, Collection $history): array
    {
        $warnings = [];

        // Check partner repeats
        foreach ([$teamA, $teamB] as $team) {
            if (count($team) === 2) {
                $times = $this->getTimesPlayed($team[0], $team[1], 'partner', $history);
                if ($times > 0) {
                    $warnings[] = ['player_a' => $team[0], 'player_b' => $team[1], 'type' => 'partner', 'times' => $times];
                }
            }
        }

        // Check opponent repeats
        foreach ($teamA as $a) {
            foreach ($teamB as $b) {
                $times = $this->getTimesPlayed($a, $b, 'opponent', $history);
                if ($times > 0) {
                    $warnings[] = ['player_a' => $a, 'player_b' => $b, 'type' => 'opponent', 'times' => $times];
                }
            }
        }

        return $warnings;
    }

    /**
     * @param  list<int>  $ids
     * @return Collection<int, OpenPlayRotationHistory>
     */
    private function getRotationHistory(OpenPlaySession $session, array $ids): Collection
    {
        return OpenPlayRotationHistory::query()
            ->where('open_play_session_id', $session->id)
            ->where(function ($q) use ($ids): void {
                $q->whereIn('participant_a_id', $ids)
                    ->whereIn('participant_b_id', $ids);
            })
            ->get();
    }

    /**
     * Generate combinations of size $k from the given array.
     *
     * @param  list<int>  $items
     * @return list<list<int>>
     */
    private function generateGroups(array $items, int $k): array
    {
        $n = count($items);
        if ($n < $k) {
            return [];
        }

        // Limit to avoid combinatorial explosion
        if ($n > 8) {
            $items = array_slice($items, 0, 8);
            $n = 8;
        }

        $groups = [];
        $this->combinations($items, $k, 0, [], $groups);

        return $groups;
    }

    /**
     * @param  list<int>  $items
     * @param  list<int>  $current
     * @param  list<list<int>>  $result
     */
    private function combinations(array $items, int $k, int $start, array $current, array &$result): void
    {
        if (count($current) === $k) {
            $result[] = $current;

            return;
        }

        for ($i = $start; $i < count($items); $i++) {
            $current[] = $items[$i];
            $this->combinations($items, $k, $i + 1, $current, $result);
            array_pop($current);
        }
    }
}
