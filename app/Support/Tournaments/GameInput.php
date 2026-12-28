<?php

namespace App\Support\Tournaments;

use App\Support\OpenPlay\GameRules;

/** Checks the scoring rules a tournament or a division is sent with. */
final class GameInput
{
    /**
     * @param  array<string, mixed>  $game
     */
    public static function problem(array $game): ?string
    {
        $target = (int) ($game['target'] ?? 0);

        if (! in_array($target, [11, 15, 21], true)
            || ! in_array((int) ($game['best_of'] ?? 0), [1, 3], true)
            || ! in_array((string) ($game['scoring'] ?? ''), ['side_out', 'rally'], true)) {
            return 'Choose the game rules.';
        }

        $cap = $game['cap'] ?? null;
        $limit = $game['time_limit_minutes'] ?? null;

        if ($cap !== null && filter_var($cap, FILTER_VALIDATE_INT) === false) {
            return 'Enter the score cap as a number, or leave it empty.';
        }

        if ($limit !== null && filter_var($limit, FILTER_VALIDATE_INT, ['options' => ['min_range' => 5, 'max_range' => 120]]) === false) {
            return 'Set the time limit between 5 and 120 minutes, or leave it empty.';
        }

        return GameRules::capProblem($cap === null ? null : (int) $cap, $target);
    }
}
