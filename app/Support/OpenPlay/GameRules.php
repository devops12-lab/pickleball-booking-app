<?php

namespace App\Support\OpenPlay;

use App\Models\OpenPlayGroup;
use App\Models\OpenPlaySession;
use Closure;

/**
 * The scoring rules a match is played by: the session's, or its skill group's own.
 *
 * A match keeps the rules it started with, so later changes only reach new matches.
 */
final class GameRules
{
    /** How far past the target score a cap may be. */
    public const int CAP_ROOM = 10;

    /**
     * The cap ends a game at that score whatever the lead. The time limit never
     * ends a match by itself: it tells the scorer when the leader may win.
     *
     * @return array{target: int, win_by: int, best_of: int, scoring: string, cap?: int, time_limit_minutes?: int}
     */
    public static function for(OpenPlaySession $session, OpenPlayGroup|int|null $group = null): array
    {
        $group = is_int($group) ? OpenPlayGroup::query()->find($group) : $group;
        $config = is_array($session->queue_config) ? ($session->queue_config['scoring'] ?? []) : [];
        $target = (int) ($group?->target_score ?? $config['target'] ?? 11);
        $cap = (int) ($group?->score_cap ?? $config['cap'] ?? 0);

        return [
            'target' => $target,
            'win_by' => (int) ($group?->win_by ?? $config['win_by'] ?? 2),
            'best_of' => (int) ($config['best_of'] ?? 1),
            'scoring' => ($config['type'] ?? 'side_out') === 'rally' ? 'rally' : 'side_out',
        ] + array_filter([
            // A group that plays to a higher score doesn't take a session cap below it.
            'cap' => $cap >= $target ? $cap : 0,
            'time_limit_minutes' => (int) ($group?->time_limit_minutes ?? $config['time_limit_minutes'] ?? 0),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function validation(string $prefix = ''): array
    {
        return [
            $prefix.'target_score' => ['nullable', 'integer', 'in:11,15,21'],
            $prefix.'win_by' => ['nullable', 'integer', 'in:1,2'],
            $prefix.'score_cap' => ['nullable', 'integer', 'min:11', 'max:'.(21 + self::CAP_ROOM)],
            $prefix.'time_limit_minutes' => ['nullable', 'integer', 'min:5', 'max:120'],
        ];
    }

    /** Why a cap doesn't suit a target score, or null when it does. */
    public static function capProblem(?int $cap, int $target): ?string
    {
        $highest = $target + self::CAP_ROOM;

        return $cap === null || ($cap >= $target && $cap <= $highest)
            ? null
            : "Set the cap between {$target} and {$highest}, or leave it empty.";
    }

    /** For a form that sends the cap and the target together. */
    public static function capRule(int $target): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($target): void {
            $problem = self::capProblem(is_numeric($value) ? (int) $value : null, $target);

            if ($problem !== null) {
                $fail($problem);
            }
        };
    }
}
