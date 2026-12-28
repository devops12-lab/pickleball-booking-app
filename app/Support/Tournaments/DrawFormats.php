<?php

namespace App\Support\Tournaments;

/**
 * What each tournament format needs and produces: the fewest entries, how many
 * matches a full draw has, and which kinds of match it makes.
 */
final class DrawFormats
{
    public const string SINGLE = 'single_elimination';

    public const string DOUBLE = 'double_elimination';

    public const string ROUND_ROBIN = 'round_robin';

    public const string POOLS_SINGLE = 'pool_knockout';

    public const string POOLS_DOUBLE = 'pool_double_elimination';

    /** @var list<string> */
    public const array ALL = [self::SINGLE, self::DOUBLE, self::ROUND_ROBIN, self::POOLS_SINGLE, self::POOLS_DOUBLE];

    /** @var array<string, string> */
    public const array LABELS = [
        self::SINGLE => 'Single elimination',
        self::DOUBLE => 'Double elimination',
        self::ROUND_ROBIN => 'Round robin',
        self::POOLS_SINGLE => 'Pools, then knockout',
        self::POOLS_DOUBLE => 'Pools, then double elimination',
    ];

    public static function hasPools(string $format): bool
    {
        return in_array($format, [self::POOLS_SINGLE, self::POOLS_DOUBLE], true);
    }

    public static function isDouble(string $format): bool
    {
        return in_array($format, [self::DOUBLE, self::POOLS_DOUBLE], true);
    }

    public static function fewestEntries(string $format, ?int $pools): int
    {
        return match (true) {
            self::hasPools($format) => max(2, (int) ($pools ?? 2)) * 2,
            $format === self::DOUBLE, $format === self::ROUND_ROBIN => 3,
            default => 2,
        };
    }

    /** Matches a full draw plays at most. */
    public static function matches(string $format, int $entries, ?int $pools, bool $hasReset = true): int
    {
        $pools = max(2, (int) ($pools ?? 2));
        // Everyone but the champion loses twice, and the champion can lose once.
        $double = fn (int $teams): int => 2 * $teams - 2 + ($hasReset ? 1 : 0);

        return match ($format) {
            self::ROUND_ROBIN => intdiv($entries * ($entries - 1), 2),
            self::POOLS_SINGLE => self::poolMatches($entries, $pools) + $pools * 2 - 1,
            self::POOLS_DOUBLE => self::poolMatches($entries, $pools) + $double($pools * 2),
            self::DOUBLE => $double($entries),
            default => $entries - 1,
        };
    }

    /**
     * Every stage and round the draw can have, so courts can be checked for all of them.
     *
     * @return list<array{0: string, 1: int}>
     */
    public static function kinds(string $format, int $entries, ?int $pools): array
    {
        $pools = max(2, (int) ($pools ?? 2));

        if ($format === self::ROUND_ROBIN || self::hasPools($format)) {
            $largest = $format === self::ROUND_ROBIN ? $entries : (int) ceil($entries / $pools);
            $rounds = $largest % 2 === 0 ? $largest - 1 : $largest;
            $group = array_map(fn (int $round): array => ['group', $round], range(1, max(1, $rounds)));

            return $format === self::ROUND_ROBIN
                ? $group
                : [...$group, ...self::knockoutKinds($pools * 2, self::isDouble($format))];
        }

        return self::knockoutKinds($entries, self::isDouble($format));
    }

    /**
     * The stage of a knockout match, counted back from the end of its bracket. In
     * a double elimination the winners final stands for a semifinal, because the
     * grand final still follows.
     */
    public static function knockoutStage(string $side, int $round, int $rounds, bool $isDouble): string
    {
        if ($side === 'losers') {
            return 'losers';
        }

        if ($side !== 'winners') {
            return 'finals';
        }

        return match ($rounds - $round + ($isDouble ? 1 : 0)) {
            0 => 'finals',
            1 => 'semifinals',
            2 => 'quarterfinals',
            default => 'early_rounds',
        };
    }

    /** What players call a round of a double elimination. */
    public static function doubleRoundName(string $side, int $round, int $rounds, int $losersRounds): string
    {
        return match ($side) {
            'grand_final' => 'Grand final',
            'grand_final_reset' => 'Grand final reset',
            'losers' => $round === $losersRounds ? 'Losers final' : "Losers round {$round}",
            default => $round === $rounds ? 'Winners final' : "Winners round {$round}",
        };
    }

    /** Knockout rounds a field of this size needs. */
    public static function rounds(int $entries): int
    {
        return max(1, (int) ceil(log(max($entries, 2), 2)));
    }

    /**
     * @return list<array{0: string, 1: int}>
     */
    private static function knockoutKinds(int $entries, bool $isDouble): array
    {
        $rounds = self::rounds($entries);
        $kinds = [];

        for ($round = 1; $round <= $rounds; $round++) {
            $kinds[] = [self::knockoutStage('winners', $round, $rounds, $isDouble), $round];
        }

        if ($isDouble) {
            for ($round = 1; $round <= ($rounds - 1) * 2; $round++) {
                $kinds[] = ['losers', $round];
            }

            $kinds[] = ['finals', $rounds + 1];
            $kinds[] = ['finals', $rounds + 2];
        }

        return $kinds;
    }

    /** Entries are spread evenly, and everyone in a pool plays everyone else in it. */
    private static function poolMatches(int $entries, int $pools): int
    {
        $total = 0;

        for ($pool = 0; $pool < $pools; $pool++) {
            $size = intdiv($entries, $pools) + ($pool < $entries % $pools ? 1 : 0);
            $total += intdiv($size * ($size - 1), 2);
        }

        return $total;
    }
}
