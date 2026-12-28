<?php

namespace App\Support\OpenPlay;

use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Builds round-robin rounds. It knows nothing about the database.
 *
 * Hard rules come first: nobody plays twice in a round, no court is used twice in
 * a round, and nobody passes their game limit. Within those it evens out games,
 * then partners, opponents and rest together: someone who has rested less only plays
 * when that avoids enough repeats to be worth it. The same input and seed always give
 * the same rounds.
 *
 * A side is a list of player ids: one for singles, two for doubles.
 */
class RoundRobinScheduler
{
    private const int PARTNER_COST = 60;

    private const int OPPONENT_COST = 10;

    /** Per player and round of rest given up, compared with whoever has waited longest. */
    private const int REST_COST = 8;

    /** Passes over every possible swap while improving one round. */
    private const int PASSES = 6;

    private Randomizer $random;

    /** @var array<string, int> */
    private array $partners = [];

    /** @var array<string, int> */
    private array $opponents = [];

    /** @var array<int, int> */
    private array $games = [];

    /** @var array<int, int> Rounds since each player last played. */
    private array $rested = [];

    private int $longestWait = 0;

    /**
     * Doubles where partners change every round.
     *
     * @param  list<int>  $players
     * @param  array{games?: array<int, int>, partners?: array<string, int>, opponents?: array<string, int>}  $history
     * @param  int|null  $rounds  Null: until everyone reaches the limit.
     * @return list<list<array{0: list<int>, 1: list<int>}>>
     */
    public function rotating(array $players, int $courts, ?int $rounds, ?int $gameLimit, int $seed, array $history = []): array
    {
        $this->random = new Randomizer(new Mt19937($seed));
        $best = [];
        $bestCost = INF;
        // Big groups rarely need a second try, and each try costs more.
        $attempts = count($players) > 48 ? 1 : max(2, intdiv(320, max(8, count($players))));

        for ($attempt = 0; $attempt < $attempts; $attempt++) {
            $this->reset($players, $history);
            $built = $this->rotatingAttempt($players, $courts, $rounds, $gameLimit);
            $cost = $this->cost($built);

            if ($cost < $bestCost) {
                [$best, $bestCost] = [$built, $cost];
            }
        }

        $perfect = $history === [] ? $this->everyPartnerOnce($players, $courts, $rounds ?? $gameLimit ?? 0) : null;

        if ($perfect !== null && ($gameLimit === null || count($perfect) <= $gameLimit)) {
            $this->reset($players, []);
            $perfect = array_map($this->bestOpponents(...), $perfect);

            if ($this->cost($perfect) < $bestCost) {
                return $perfect;
            }
        }

        return $best;
    }

    /**
     * Sides that stay the same: fixed partners or singles. Every side meets every
     * other once before anyone meets twice.
     *
     * @param  list<list<int>>  $sides
     * @param  array{games?: array<int, int>, opponents?: array<string, int>}  $history
     * @param  int|null  $rounds  Null: until everyone reaches the limit, or has met everyone.
     * @return list<list<array{0: list<int>, 1: list<int>}>>
     */
    public function fixedSides(array $sides, int $courts, ?int $rounds, ?int $gameLimit, int $seed, array $history = []): array
    {
        $this->random = new Randomizer(new Mt19937($seed));
        $count = count($sides);
        $order = $this->random->shuffleArray(range(0, $count - 1));
        $perRound = min($courts, intdiv($count, 2));
        $games = array_map(fn (array $side): int => (int) ($history['games'][$side[0]] ?? 0), $sides);
        $met = [];

        for ($i = 0; $i < $count; $i++) {
            for ($j = $i + 1; $j < $count; $j++) {
                $met["{$i}-{$j}"] = (int) ($history['opponents'][self::key($sides[$i][0], $sides[$j][0])] ?? 0);
            }
        }

        $isFresh = array_sum($games) === 0 && array_sum($met) === 0;
        $circle = $this->circle($order);
        $cycle = count($circle);
        $pairs = $gameLimit !== null && $rounds === null && $isFresh
            ? $this->evenPairs($order, $gameLimit)
            : null;
        $candidates = [];

        // With a court for every pair, whole circle rounds are already perfect.
        if ($isFresh && $perRound === intdiv($count, 2) && $gameLimit === null) {
            $candidates[] = array_map(fn (int $round): array => $circle[$round % $cycle], range(0, ($rounds ?? $cycle) - 1));
        }

        if ($isFresh && $perRound === intdiv($count, 2) && $rounds === null && $gameLimit !== null && $count % 2 === 0) {
            $candidates[] = array_map(fn (int $round): array => $circle[$round % $cycle], range(0, $gameLimit - 1));
        }

        $attempts = $count > 40 ? 1 : max(4, intdiv(400, max(10, $count)));

        for ($attempt = 0; $attempt < $attempts; $attempt++) {
            $candidates[] = $this->pack($count, $perRound, $rounds, $gameLimit, $games, $met, $pairs, $attempt === 0 ? array_merge(...$circle) : null);
        }

        usort($candidates, fn (array $a, array $b): int => $this->rank($a, $games, $met, $rounds) <=> $this->rank($b, $games, $met, $rounds));

        return array_map(
            fn (array $round): array => array_map(fn (array $pair): array => [$sides[$pair[0]], $sides[$pair[1]]], $round),
            $candidates[0],
        );
    }

    public static function key(int $one, int $two): string
    {
        return $one < $two ? "{$one}-{$two}" : "{$two}-{$one}";
    }

    /**
     * @param  list<int>  $players
     * @param  array<string, mixed>  $history
     */
    private function reset(array $players, array $history): void
    {
        $this->partners = $history['partners'] ?? [];
        $this->opponents = $history['opponents'] ?? [];

        foreach ($players as $id) {
            $this->games[$id] = (int) ($history['games'][$id] ?? 0);
            $this->rested[$id] = 0;
        }
    }

    /**
     * @param  list<int>  $players
     * @return list<list<array{0: list<int>, 1: list<int>}>>
     */
    private function rotatingAttempt(array $players, int $courts, ?int $rounds, ?int $gameLimit): array
    {
        $built = [];

        while ($rounds === null || count($built) < $rounds) {
            $free = $gameLimit === null
                ? $players
                : array_values(array_filter($players, fn (int $id): bool => $this->games[$id] < $gameLimit));
            $matches = min($courts, intdiv(count($free), 4));

            if ($matches === 0) {
                break;
            }

            // Fewest games first, then longest rest. The shuffle settles ties.
            $free = $this->random->shuffleArray($free);
            usort($free, fn (int $a, int $b): int => $this->turn($a) <=> $this->turn($b));

            $round = $this->improve($free, $matches);
            $this->play($round, $players);
            $built[] = $round;
        }

        return $built;
    }

    /** @return array{0: int, 1: int} */
    private function turn(int $id): array
    {
        return [$this->games[$id], -$this->rested[$id]];
    }

    /**
     * Swap players until no swap helps. Someone sitting out only swaps in for a
     * player with as many games, so games stay even.
     *
     * @param  list<int>  $line
     * @return list<array{0: list<int>, 1: list<int>}>
     */
    private function improve(array $line, int $matches): array
    {
        $playing = $matches * 4;
        $last = $this->games[$line[$playing - 1]];
        $seats = count($line);

        while ($seats > $playing && $this->games[$line[$seats - 1]] !== $last) {
            $seats--;
        }

        $this->longestWait = max(array_map(fn (int $id): int => $this->rested[$id], $line));

        // Seats 0 to 3 are the first match: 0 and 1 against 2 and 3.
        $front = $this->random->shuffleArray(array_slice($line, 0, $playing));
        $line = [...$front, ...array_slice($line, $playing)];
        $costs = [];
        $passes = $playing > 48 ? 2 : self::PASSES;

        for ($match = 0; $match < $matches; $match++) {
            $costs[$match] = $this->matchCost($line, $match);
        }

        for ($pass = 0; $pass < $passes && array_sum($costs) > 0; $pass++) {
            $changed = false;

            for ($i = 0; $i < $playing; $i++) {
                $one = intdiv($i, 4);

                for ($j = $i + 1; $j < $seats; $j++) {
                    $two = $j < $playing ? intdiv($j, 4) : null;

                    if ($two === null && $this->games[$line[$i]] !== $this->games[$line[$j]]) {
                        continue;
                    }

                    $before = $costs[$one] + ($two === null || $two === $one ? 0 : $costs[$two]);

                    if ($before === 0) {
                        continue;
                    }

                    [$line[$i], $line[$j]] = [$line[$j], $line[$i]];
                    $newOne = $this->matchCost($line, $one);
                    $newTwo = $two === null || $two === $one ? 0 : $this->matchCost($line, $two);

                    if ($newOne + $newTwo < $before) {
                        $costs[$one] = $newOne;

                        if ($two !== null && $two !== $one) {
                            $costs[$two] = $newTwo;
                        }

                        $changed = true;
                    } else {
                        [$line[$i], $line[$j]] = [$line[$j], $line[$i]];
                    }
                }
            }

            if (! $changed) {
                break;
            }
        }

        return array_map(
            fn (int $m): array => [[$line[$m * 4], $line[$m * 4 + 1]], [$line[$m * 4 + 2], $line[$m * 4 + 3]]],
            range(0, $matches - 1),
        );
    }

    /** @param  list<int>  $line */
    private function matchCost(array $line, int $match): int
    {
        [$a, $b, $c, $d] = [$line[$match * 4], $line[$match * 4 + 1], $line[$match * 4 + 2], $line[$match * 4 + 3]];

        $rest = 4 * $this->longestWait - $this->rested[$a] - $this->rested[$b] - $this->rested[$c] - $this->rested[$d];

        return $this->pairingCost([$a, $b], [$c, $d]) + self::REST_COST * $rest;
    }

    /**
     * Repeats cost more each time, so they spread out.
     *
     * @param  list<int>  $one
     * @param  list<int>  $two
     */
    private function pairingCost(array $one, array $two): int
    {
        $cost = 0;

        foreach ([$one, $two] as $side) {
            $cost += self::PARTNER_COST * ($this->partners[self::key($side[0], $side[1])] ?? 0) ** 2;
        }

        foreach ($one as $a) {
            foreach ($two as $b) {
                $cost += self::OPPONENT_COST * ($this->opponents[self::key($a, $b)] ?? 0) ** 2;
            }
        }

        return $cost;
    }

    /**
     * @param  list<array{0: list<int>, 1: list<int>}>  $round
     * @param  list<int>  $players
     */
    private function play(array $round, array $players): void
    {
        foreach ($players as $id) {
            $this->rested[$id]++;
        }

        foreach ($round as [$one, $two]) {
            foreach ([$one, $two] as $side) {
                $key = self::key($side[0], $side[1]);
                $this->partners[$key] = ($this->partners[$key] ?? 0) + 1;
            }

            foreach ($one as $a) {
                foreach ($two as $b) {
                    $key = self::key($a, $b);
                    $this->opponents[$key] = ($this->opponents[$key] ?? 0) + 1;
                }
            }

            foreach ([...$one, ...$two] as $id) {
                $this->games[$id]++;
                $this->rested[$id] = 0;
            }
        }
    }

    /**
     * How far the rounds just played are from everyone meeting evenly.
     *
     * @param  list<mixed>  $rounds
     */
    private function cost(array $rounds): int
    {
        $square = fn (int $times): int => $times ** 2;

        return self::PARTNER_COST * array_sum(array_map($square, $this->partners))
            + self::OPPONENT_COST * array_sum(array_map($square, $this->opponents))
            + count($rounds);
    }

    /**
     * When everyone plays every round, partners can be all different until each has
     * played with everyone. Returns pairs, not yet put against each other.
     *
     * @param  list<int>  $players
     * @return list<list<list<int>>>|null
     */
    private function everyPartnerOnce(array $players, int $courts, int $rounds): ?array
    {
        $count = count($players);

        if ($count % 4 !== 0 || $courts < intdiv($count, 4) || $rounds < 1 || $rounds > $count - 1) {
            return null;
        }

        return array_slice($this->circle($this->random->shuffleArray($players)), 0, $rounds);
    }

    /**
     * Put a round's pairs against the pairs they have met least.
     *
     * @param  list<list<int>>  $pairs
     * @return list<array{0: list<int>, 1: list<int>}>
     */
    private function bestOpponents(array $pairs): array
    {
        $best = [];
        $bestCost = INF;

        $tries = max(3, min(40, intdiv(160, count($pairs))));

        for ($try = 0; $try < $tries; $try++) {
            $line = $this->random->shuffleArray($pairs);
            $count = count($line);

            do {
                $changed = false;

                for ($i = 0; $i < $count; $i++) {
                    for ($j = $i + 1; $j < $count; $j++) {
                        if (intdiv($i, 2) === intdiv($j, 2)) {
                            continue;
                        }

                        $before = $this->pairingCost($line[$i], $line[$i ^ 1]) + $this->pairingCost($line[$j], $line[$j ^ 1]);
                        $after = $this->pairingCost($line[$j], $line[$i ^ 1]) + $this->pairingCost($line[$i], $line[$j ^ 1]);

                        if ($after < $before) {
                            [$line[$i], $line[$j]] = [$line[$j], $line[$i]];
                            $changed = true;
                        }
                    }
                }
            } while ($changed);

            $round = array_chunk($line, 2);
            $cost = array_sum(array_map(fn (array $match): int => $this->pairingCost($match[0], $match[1]), $round));

            if ($cost < $bestCost) {
                [$best, $bestCost] = [$round, $cost];
            }
        }

        $this->play($best, array_merge(...$pairs));

        return $best;
    }

    /**
     * The circle method: every pair once, in as few rounds as possible.
     *
     * @param  list<int>  $items
     * @return list<list<array{0: int, 1: int}>>
     */
    private function circle(array $items): array
    {
        $ring = count($items) % 2 === 0 ? $items : [...$items, null];
        $count = count($ring);
        $rounds = [];

        for ($round = 0; $round < $count - 1; $round++) {
            $pairs = [];

            for ($i = 0; $i < $count / 2; $i++) {
                if ($ring[$i] !== null && $ring[$count - 1 - $i] !== null) {
                    $pairs[] = [$ring[$i], $ring[$count - 1 - $i]];
                }
            }

            $rounds[] = $pairs;
            $ring = [$ring[0], $ring[$count - 1], ...array_slice($ring, 1, $count - 2)];
        }

        return $rounds;
    }

    /**
     * Pairs that give every side exactly this many games, repeating only when
     * everyone has met. The caller has checked that sides times games is even.
     *
     * @param  list<int>  $order
     * @return array<string, int> Times each pair plays.
     */
    private function evenPairs(array $order, int $games): array
    {
        $count = count($order);
        $pairs = [];
        $add = function (int $i, int $j) use ($order, $count, &$pairs): void {
            $key = self::key($order[$i], $order[$j % $count]);
            $pairs[$key] = ($pairs[$key] ?? 0) + 1;
        };

        for (; $games >= $count - 1; $games -= $count - 1) {
            for ($i = 0; $i < $count; $i++) {
                for ($j = $i + 1; $j < $count; $j++) {
                    $add($i, $j);
                }
            }
        }

        for ($step = 1; $step <= intdiv($games, 2); $step++) {
            for ($i = 0; $i < $count; $i++) {
                $add($i, $i + $step);
            }
        }

        if ($games % 2 === 1) {
            for ($i = 0; $i < $count / 2; $i++) {
                $add($i, $i + intdiv($count, 2));
            }
        }

        return $pairs;
    }

    /**
     * Fill rounds one at a time, giving the next game to whoever is most behind.
     *
     * @param  array<int, int>  $games
     * @param  array<string, int>  $met
     * @param  array<string, int>|null  $pairs  Only these pairs, this often.
     * @param  list<array{0: int, 1: int}>|null  $order  Take pairs in this order.
     * @return list<list<array{0: int, 1: int}>>
     */
    private function pack(int $count, int $perRound, ?int $rounds, ?int $gameLimit, array $games, array $met, ?array $pairs, ?array $order): array
    {
        $built = [];
        $rested = array_fill(0, $count, 0);
        $isEveryoneOnce = $pairs === null && $rounds === null && $gameLimit === null;
        $pairs ??= $isEveryoneOnce ? array_map(fn (int $times): int => $times === 0 ? 1 : 0, $met) : null;
        $place = $order === null ? [] : array_flip(array_map(fn (array $pair): string => self::key($pair[0], $pair[1]), $order));
        $keys = array_keys($met);

        while ($rounds === null || count($built) < $rounds) {
            $left = array_fill(0, $count, 0);

            foreach ($pairs ?? [] as $key => $times) {
                [$i, $j] = array_map('intval', explode('-', (string) $key));
                $left[$i] += $times;
                $left[$j] += $times;
            }

            $choices = [];

            foreach ($this->random->shuffleArray($keys) as $key) {
                [$i, $j] = array_map('intval', explode('-', $key));

                if (($pairs !== null && ($pairs[$key] ?? 0) === 0)
                    || ($gameLimit !== null && max($games[$i], $games[$j]) >= $gameLimit)) {
                    continue;
                }

                $choices[] = [
                    'pair' => [$i, $j],
                    'key' => $key,
                    // Those with the most games left can't wait; otherwise the fewest games go first.
                    'sort' => $pairs !== null
                        ? [$order === null ? -max($left[$i], $left[$j]) : 0, $order === null ? -($left[$i] + $left[$j]) : $place[$key], -($rested[$i] + $rested[$j])]
                        : [$met[$key], $games[$i] + $games[$j], $order === null ? -($rested[$i] + $rested[$j]) : $place[$key]],
                ];
            }

            usort($choices, fn (array $a, array $b): int => $a['sort'] <=> $b['sort']);
            $round = [];
            $busy = [];

            foreach ($choices as $choice) {
                [$i, $j] = $choice['pair'];

                if (count($round) === $perRound || isset($busy[$i]) || isset($busy[$j])) {
                    continue;
                }

                $busy[$i] = $busy[$j] = true;
                $round[] = [$i, $j];
                $games[$i]++;
                $games[$j]++;
                $met[$choice['key']]++;

                if ($pairs !== null) {
                    $pairs[$choice['key']]--;
                }
            }

            if ($round === []) {
                break;
            }

            foreach ($rested as $side => $wait) {
                $rested[$side] = isset($busy[$side]) ? 0 : $wait + 1;
            }

            $built[] = $round;
        }

        return $built;
    }

    /**
     * Best first: most games played, evenly shared, few repeats, few rounds.
     *
     * @param  list<list<array{0: int, 1: int}>>  $built
     * @param  array<int, int>  $games
     * @param  array<string, int>  $met
     * @return list<int>
     */
    private function rank(array $built, array $games, array $met, ?int $rounds): array
    {
        $matches = 0;

        foreach ($built as $round) {
            foreach ($round as [$i, $j]) {
                $games[$i]++;
                $games[$j]++;
                $met[self::key($i, $j)]++;
                $matches++;
            }
        }

        return [
            max($games) - min($games),
            -$matches,
            array_sum(array_map(fn (int $times): int => $times ** 2, $met)),
            $rounds === null ? count($built) : 0,
        ];
    }
}
