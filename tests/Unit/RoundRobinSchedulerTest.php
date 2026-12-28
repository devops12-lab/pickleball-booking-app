<?php

use App\Support\OpenPlay\RoundRobinScheduler;

/** Checks the hard rules and returns games, partner and opponent counts. */
function tallyRounds(array $rounds, int $courts): array
{
    $games = $partners = $opponents = [];

    foreach ($rounds as $round) {
        $ids = array_merge(...array_map(fn (array $m): array => [...$m[0], ...$m[1]], $round));
        expect(count($ids))->toBe(count(array_unique($ids)))
            ->and(count($round))->toBeLessThanOrEqual($courts)->toBeGreaterThan(0);

        foreach ($ids as $id) {
            $games[$id] = ($games[$id] ?? 0) + 1;
        }

        foreach ($round as [$a, $b]) {
            foreach ([$a, $b] as $side) {
                if (count($side) === 2) {
                    $key = RoundRobinScheduler::key(...$side);
                    $partners[$key] = ($partners[$key] ?? 0) + 1;
                }
            }
            foreach ($a as $x) {
                foreach ($b as $y) {
                    $key = RoundRobinScheduler::key($x, $y);
                    $opponents[$key] = ($opponents[$key] ?? 0) + 1;
                }
            }
        }
    }

    return ['games' => $games, 'partners' => $partners, 'opponents' => $opponents];
}

test('rotating partners share games evenly and rarely repeat', function (int $players, int $courts, int $rounds, int $maxPartner, int $maxOpponent): void {
    $built = (new RoundRobinScheduler)->rotating(range(1, $players), $courts, $rounds, null, 7);
    $tally = tallyRounds($built, $courts);

    expect($built)->toHaveCount($rounds)
        ->and($tally['games'])->toHaveCount($players)
        ->and(max($tally['games']) - min($tally['games']))->toBeLessThanOrEqual(1)
        ->and(max($tally['partners']))->toBeLessThanOrEqual($maxPartner)
        ->and(max($tally['opponents']))->toBeLessThanOrEqual($maxOpponent);
})->with([
    '4 on 1' => [4, 1, 3, 1, 2],
    '5 on 1' => [5, 1, 5, 1, 2],
    '6 on 1' => [6, 1, 6, 1, 3],
    '8 on 2' => [8, 2, 7, 1, 3],
    '8 on 1' => [8, 1, 14, 1, 3],
    '12 on 1' => [12, 1, 12, 1, 3],
    '9 on 2' => [9, 2, 9, 1, 3],
    '12 on 3' => [12, 3, 8, 1, 3],
    '16 on 4' => [16, 4, 7, 1, 2],
    '24 on 6' => [24, 6, 7, 1, 2],
    '48 on 12' => [48, 12, 7, 1, 2],
    'courts left over' => [7, 5, 7, 1, 3],
]);

test('a game limit gives everyone exactly that many games', function (int $players, int $courts, int $limit): void {
    $tally = tallyRounds((new RoundRobinScheduler)->rotating(range(1, $players), $courts, null, $limit, 3), $courts);

    expect(array_values(array_unique($tally['games'])))->toBe([$limit])->and($tally['games'])->toHaveCount($players);
})->with([[8, 2, 5], [10, 2, 4], [5, 1, 4], [7, 1, 4], [14, 3, 6]]);

test('sides that stay the same meet every other side once', function (int $sides, int $courts, int $size, int $mostRounds): void {
    $list = array_map(fn (int $i): array => $size === 1 ? [$i] : [$i, $i + 100], range(1, $sides));
    $built = (new RoundRobinScheduler)->fixedSides($list, $courts, null, null, 5);
    $tally = tallyRounds($built, $courts);

    expect(array_sum(array_map('count', $built)))->toBe(intdiv($sides * ($sides - 1), 2))
        ->and(array_values(array_unique($tally['opponents'])))->toBe([1])
        ->and(count($built))->toBeLessThanOrEqual($mostRounds);
})->with([[2, 1, 2, 1], [6, 3, 2, 5], [7, 3, 1, 7], [8, 2, 2, 15], [10, 5, 1, 9], [9, 2, 1, 19]]);

test('sides that stay the same share a game limit evenly', function (int $sides, int $courts, int $limit): void {
    $tally = tallyRounds((new RoundRobinScheduler)->fixedSides(array_map(fn (int $i): array => [$i], range(1, $sides)), $courts, null, $limit, 5), $courts);

    expect(array_values(array_unique($tally['games'])))->toBe([$limit]);

    if ($limit < $sides) {
        expect(max($tally['opponents']))->toBe(1);
    }
})->with([[8, 4, 3], [9, 4, 4], [10, 2, 3], [6, 2, 7]]);

test('fewer rounds than a full round robin still share games', function (): void {
    $tally = tallyRounds((new RoundRobinScheduler)->fixedSides(array_map(fn (int $i): array => [$i], range(1, 10)), 2, 6, null, 9), 2);

    expect(array_sum($tally['games']))->toBe(24)
        ->and(max($tally['games']) - min($tally['games']))->toBeLessThanOrEqual(1)
        ->and(max($tally['opponents']))->toBe(1);
});

test('the same seed gives the same rounds and another seed gives others', function (): void {
    $build = fn (int $seed): array => (new RoundRobinScheduler)->rotating(range(1, 12), 3, 6, null, $seed);

    expect($build(42))->toBe($build(42))->and($build(42))->not->toBe($build(43));
});

test('earlier games count when the rest is rebuilt', function (): void {
    $first = (new RoundRobinScheduler)->rotating(range(1, 8), 2, 3, null, 1);
    $history = tallyRounds($first, 2);
    // A ninth player arrives after three rounds.
    $rest = (new RoundRobinScheduler)->rotating(range(1, 9), 2, 5, null, 2, $history);
    $tally = tallyRounds([...$first, ...$rest], 2);

    expect($tally['games'][9])->toBe(5)
        ->and(max($tally['partners']))->toBeLessThanOrEqual(2);
});
