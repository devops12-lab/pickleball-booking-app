<?php

namespace App\Support\OpenPlay;

use App\Models\OpenPlayMatch;
use App\Models\OpenPlaySession;
use Closure;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Counts results per participant from the completed matches of a session.
 *
 * Shared by the standings board, playoff qualification and the queue order,
 * so all of them use one rule.
 */
final class StandingsTally
{
    /**
     * @return array{wins: array<int, int>, losses: array<int, int>}
     */
    public static function forSession(OpenPlaySession $session): array
    {
        $rows = self::count($session->matches()->where('status', 'completed')->get());

        return [
            'wins' => array_filter(array_map(fn (array $row): int => $row['wins'], $rows)),
            'losses' => array_filter(array_map(fn (array $row): int => $row['losses'], $rows)),
        ];
    }

    /**
     * Playoff matches are left out: they decide the bracket, not the standings
     * that qualified the players for it.
     *
     * @return array<int, array{wins: int, losses: int, points_for: int, points_against: int}>
     */
    public static function qualifying(OpenPlaySession $session): array
    {
        return self::count(self::qualifyingMatches($session)->get(['team_a', 'team_b', 'score', 'winner_side']));
    }

    /** @return HasMany<OpenPlayMatch, OpenPlaySession> */
    public static function qualifyingMatches(OpenPlaySession $session): HasMany
    {
        return $session->matches()
            ->where(function ($query): void {
                $query->where('stage', 'qualifying')->orWhereNull('stage');
            })
            ->where('status', 'completed');
    }

    /**
     * The same counts for each pair, keyed by both participant ids in order: "4-9".
     *
     * @param  iterable<OpenPlayMatch>  $matches
     * @return array<string, array{wins: int, losses: int, points_for: int, points_against: int}>
     */
    public static function teams(iterable $matches): array
    {
        return self::tally($matches, function (array $team): array {
            $ids = array_map('intval', $team);
            sort($ids);

            return [implode('-', $ids)];
        });
    }

    /**
     * @param  iterable<OpenPlayMatch>  $matches
     * @return array<int, array{wins: int, losses: int, points_for: int, points_against: int}>
     */
    public static function count(iterable $matches): array
    {
        return self::tally($matches, fn (array $team): array => array_map('intval', $team));
    }

    /**
     * @param  iterable<OpenPlayMatch>  $matches
     * @param  Closure(array<int, int|string>): list<int|string>  $keys  Who a side's result counts for.
     * @return array<int|string, array{wins: int, losses: int, points_for: int, points_against: int}>
     */
    private static function tally(iterable $matches, Closure $keys): array
    {
        $rows = [];

        foreach ($matches as $match) {
            [$pointsA, $pointsB] = self::points($match->score);

            foreach ([[$match->team_a, 0, $pointsA, $pointsB], [$match->team_b, 1, $pointsB, $pointsA]] as [$team, $side, $for, $against]) {
                foreach ($keys($team ?? []) as $id) {
                    $rows[$id] ??= ['wins' => 0, 'losses' => 0, 'points_for' => 0, 'points_against' => 0];
                    $rows[$id]['points_for'] += $for;
                    $rows[$id]['points_against'] += $against;

                    if ($match->winner_side !== null) {
                        $rows[$id][(int) $match->winner_side === $side ? 'wins' : 'losses']++;
                    }
                }
            }
        }

        return $rows;
    }

    /**
     * @return array{0: int, 1: int}
     */
    private static function points(?string $score): array
    {
        preg_match_all('/(\d+)\s*[-:]\s*(\d+)/', (string) $score, $games, PREG_SET_ORDER);

        return [
            array_sum(array_map(fn (array $game): int => (int) $game[1], $games)),
            array_sum(array_map(fn (array $game): int => (int) $game[2], $games)),
        ];
    }
}
