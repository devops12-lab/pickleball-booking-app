<?php

namespace App\Services\OpenPlay\Strategies;

use App\Contracts\OpenPlay\MatchmakingStrategy;
use App\Models\OpenPlayGroup;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Support\OpenPlay\Matchup;
use Illuminate\Support\Collection;

/**
 * Round Robin, planned one free court at a time.
 *
 * - Rotating partners: everyone partners everyone else once.
 * - Fixed partners: every registered team plays every other team once.
 * - Singles: every player plays every other player once.
 *
 * Players with the fewest games go first. It ends when nothing is left to play.
 */
class RoundRobinStrategy implements MatchmakingStrategy
{
    /** Players looked at first for a rotating match; the whole line is the fallback. */
    private const int WINDOW = 16;

    /** Matches that never counted, so their pairings are still to be played. */
    private const array NOT_PLAYED = ['cancelled', 'voided'];

    public function generateMatchups(
        OpenPlaySession $session,
        Collection $rankedQueue,
        int $availableCourts,
        ?OpenPlayGroup $group = null,
    ): Collection {
        $played = OpenPlayMatch::query()
            ->where('open_play_session_id', $session->id)
            ->where(fn ($query) => $query->whereNull('stage')->orWhere('stage', '!=', 'playoff'))
            ->whereNotIn('status', self::NOT_PLAYED)
            ->get(['team_a', 'team_b']);

        /** @var Collection<int, OpenPlayParticipant> $waiting */
        $waiting = $rankedQueue->values()
            ->sortBy(fn (OpenPlayParticipant $p, int $index): array => [(int) $p->games_played, $index])
            ->values();

        $isRotating = ($session->play_mode ?? 'doubles') !== 'singles' && $session->team_mode !== 'fixed_partners';

        return $isRotating
            ? $this->rotatingPartners($waiting, $played, $availableCourts)
            : $this->everyTeamOnce($this->teams($session, $waiting), $played, $availableCourts);
    }

    /**
     * @param  Collection<int, OpenPlayParticipant>  $waiting
     * @param  Collection<int, OpenPlayMatch>  $played
     * @return Collection<int, Matchup>
     */
    private function rotatingPartners(Collection $waiting, Collection $played, int $courts): Collection
    {
        $partners = [];
        $opponents = [];

        foreach ($played as $match) {
            foreach ([$match->team_a, $match->team_b] as $team) {
                if (count($team) === 2) {
                    $partners[$this->key($team)] = true;
                }
            }

            foreach ($match->team_a as $a) {
                foreach ($match->team_b as $b) {
                    $key = $this->key([$a, $b]);
                    $opponents[$key] = ($opponents[$key] ?? 0) + 1;
                }
            }
        }

        $order = $waiting->map(fn (OpenPlayParticipant $p): int => (int) $p->id)->all();
        $matchups = collect();

        while ($matchups->count() < $courts && count($order) >= 4) {
            $match = $this->bestRotation(array_slice($order, 0, self::WINDOW), $partners, $opponents)
                ?? $this->bestRotation($order, $partners, $opponents);

            if ($match === null) {
                break;
            }

            [$teamA, $teamB] = $match;
            $matchups->push(new Matchup(teamA: $teamA, teamB: $teamB, score: 1.0));
            $partners[$this->key($teamA)] = true;
            $partners[$this->key($teamB)] = true;
            $order = array_values(array_diff($order, $teamA, $teamB));
        }

        return $matchups;
    }

    /**
     * The earliest pair in line that hasn't partnered yet, against the pair that
     * is new too, waits longest and has met them least. The last few pairs can
     * share a player, so a repeat pair may fill the other side.
     *
     * @param  list<int>  $ids  In playing order.
     * @param  array<string, bool>  $partners
     * @param  array<string, int>  $opponents
     * @return array{0: list<int>, 1: list<int>}|null
     */
    private function bestRotation(array $ids, array $partners, array $opponents): ?array
    {
        $pairs = [];

        for ($i = 0, $n = count($ids); $i < $n; $i++) {
            for ($j = $i + 1; $j < $n; $j++) {
                $pairs[] = ['ids' => [$ids[$i], $ids[$j]], 'place' => $i + $j, 'new' => ! isset($partners[$this->key([$ids[$i], $ids[$j]])])];
            }
        }

        usort($pairs, fn (array $a, array $b): int => $a['place'] <=> $b['place']);

        $best = null;
        $bestCost = INF;

        foreach ($pairs as $one) {
            if (! $one['new']) {
                continue;
            }

            foreach ($pairs as $two) {
                if (array_intersect($one['ids'], $two['ids']) !== []) {
                    continue;
                }

                $met = 0;

                foreach ($one['ids'] as $a) {
                    foreach ($two['ids'] as $b) {
                        $met += $opponents[$this->key([$a, $b])] ?? 0;
                    }
                }

                $cost = ($two['new'] ? 0 : 1000) + ($one['place'] + $two['place']) * 2 + $met * 3;

                if ($cost < $bestCost) {
                    $bestCost = $cost;
                    $best = [$one['ids'], $two['ids']];
                }
            }
        }

        return $best;
    }

    /**
     * The host's registered teams with everyone waiting, or one player per team in singles.
     *
     * @param  Collection<int, OpenPlayParticipant>  $waiting
     * @return list<list<int>>
     */
    private function teams(OpenPlaySession $session, Collection $waiting): array
    {
        $order = $waiting->map(fn (OpenPlayParticipant $p): int => (int) $p->id);

        if (($session->play_mode ?? 'doubles') === 'singles') {
            return $order->map(fn (int $id): array => [$id])->all();
        }

        return $session->teams()
            ->where('is_playoff_team', false)
            ->with('members')
            ->get()
            ->map(fn ($team): array => $team->members
                ->map(fn ($member): int => (int) $member->open_play_participant_id)
                ->filter(fn (int $id): bool => $order->contains($id))
                ->sort()
                ->values()
                ->all())
            ->filter(fn (array $team): bool => count($team) === 2)
            ->sortBy(fn (array $team): int => $order->search($team[0]) + $order->search($team[1]))
            ->values()
            ->all();
    }

    /**
     * @param  list<list<int>>  $teams  In playing order.
     * @param  Collection<int, OpenPlayMatch>  $played
     * @return Collection<int, Matchup>
     */
    private function everyTeamOnce(array $teams, Collection $played, int $courts): Collection
    {
        $done = $played
            ->mapWithKeys(fn (OpenPlayMatch $m): array => [$this->meeting($m->team_a, $m->team_b) => true])
            ->all();
        $matchups = collect();
        $used = [];

        foreach ($teams as $i => $one) {
            for ($j = $i + 1; $j < count($teams) && $matchups->count() < $courts; $j++) {
                if (isset($used[$i]) || isset($used[$j]) || isset($done[$this->meeting($one, $teams[$j])])) {
                    continue;
                }

                $matchups->push(new Matchup(teamA: $one, teamB: $teams[$j], score: 1.0));
                $used[$i] = $used[$j] = true;
            }
        }

        return $matchups;
    }

    /** @param  array<int, int|string>  $ids */
    private function key(array $ids): string
    {
        $ids = array_map('intval', $ids);
        sort($ids);

        return implode('-', $ids);
    }

    /**
     * @param  array<int, int|string>  $one
     * @param  array<int, int|string>  $two
     */
    private function meeting(array $one, array $two): string
    {
        $sides = [$this->key($one), $this->key($two)];
        sort($sides);

        return implode(' vs ', $sides);
    }
}
