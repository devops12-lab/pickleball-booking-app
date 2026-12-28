<?php

namespace App\Support\Compat;

use App\Models\RatingRule;
use Illuminate\Support\Facades\Cache;

/**
 * The rating rules the Super Admin can edit. They drive new-player ratings,
 * who is ranked, and the K-factor used by the ELO calculation.
 *
 * A player's rating moves from their `minimum_matches`-th rated match of a
 * format on, and that match also ranks them. Until then they are unranked
 * (no rated matches) or provisional. `provisional_matches` only decides how
 * long the faster K-factor lasts.
 */
class RatingRules
{
    /** @var array<string, int> */
    public const DEFAULTS = [
        'initial' => 1200,
        'provisional_matches' => 5,
        'minimum_matches' => 2,
        'k_provisional' => 32,
        'k_established' => 24,
    ];

    private const CACHE_KEY = 'rating_rules';

    /**
     * Any rule missing from the cached copy takes its default, so a copy saved
     * by an older release (before `minimum_matches`) still works after a deploy.
     *
     * @return array<string, int>
     */
    public static function current(): array
    {
        $cached = Cache::remember(self::CACHE_KEY, 86400, function () {
            $row = RatingRule::query()->first();

            return $row === null ? self::DEFAULTS : [
                'initial' => (int) $row->initial,
                'provisional_matches' => (int) $row->provisional_matches,
                'minimum_matches' => (int) ($row->minimum_matches ?? self::DEFAULTS['minimum_matches']),
                'k_provisional' => (int) $row->k_provisional,
                'k_established' => (int) $row->k_established,
            ];
        });

        return [...self::DEFAULTS, ...(is_array($cached) ? $cached : [])];
    }

    /**
     * `unranked` with no rated matches, `provisional` until the minimum, then `ranked`.
     *
     * @param  array<string, int>|null  $rules
     */
    public static function status(int $ratedMatches, ?array $rules = null): string
    {
        $minimum = (int) ($rules ?? self::current())['minimum_matches'];

        return match (true) {
            $ratedMatches <= 0 => 'unranked',
            $ratedMatches < $minimum => 'provisional',
            default => 'ranked',
        };
    }

    /**
     * Whether a match moves a player's rating, given how many rated matches of
     * that format they had already played.
     *
     * @param  array<string, int>|null  $rules
     */
    public static function movesRating(int $ratedMatchesBefore, ?array $rules = null): bool
    {
        return $ratedMatchesBefore + 1 >= (int) ($rules ?? self::current())['minimum_matches'];
    }

    /**
     * @param  array<string, int>  $rules
     * @return array<string, int>
     */
    public static function save(array $rules): array
    {
        $row = RatingRule::query()->firstOrCreate([], self::DEFAULTS);
        $row->fill($rules)->save();

        Cache::forget(self::CACHE_KEY);

        return self::current();
    }
}
