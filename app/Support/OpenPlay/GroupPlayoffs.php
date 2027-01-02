<?php

namespace App\Support\OpenPlay;

use App\Models\OpenPlayGroup;
use App\Models\OpenPlaySession;
use App\Services\OpenPlay\PlayoffTeamGenerator;
use App\Services\OpenPlay\SkillGroups;
use Illuminate\Validation\Rule;

/**
 * A skill group's own playoff settings and the order its standings are decided in.
 *
 * Playoffs are off until the host turns them on for a group.
 */
final class GroupPlayoffs
{
    public const array FORMATS = ['single_elimination', 'double_elimination', 'championship_only'];

    public const array TIEBREAKERS = ['win_pct', 'wins', 'point_diff', 'points_for', 'head_to_head'];

    /**
     * @return array<string, mixed>
     */
    public static function validation(string $prefix): array
    {
        return [
            $prefix => ['nullable', 'array'],
            $prefix.'.enabled' => ['nullable', 'boolean'],
            $prefix.'.name' => ['nullable', 'string', 'max:60'],
            $prefix.'.qualify_count' => ['nullable', 'integer', 'min:2', 'max:64'],
            $prefix.'.format' => ['nullable', 'string', Rule::in(self::FORMATS)],
            $prefix.'.pairing_strategy' => ['nullable', 'string', Rule::in(PlayoffTeamGenerator::PAIRING_STRATEGIES)],
            $prefix.'.third_place_match' => ['nullable', 'boolean'],
            $prefix.'.grand_final_reset' => ['nullable', 'boolean'],
            $prefix.'.auto_generate' => ['nullable', 'boolean'],
            // Whether games come first, or everyone goes straight into the bracket.
            $prefix.'.entry' => ['nullable', 'string', 'in:stats,straight'],
            $prefix.'.tiebreakers' => ['nullable', 'array', 'max:5'],
            $prefix.'.tiebreakers.*' => ['string', 'distinct', Rule::in(self::TIEBREAKERS)],
        ];
    }

    /**
     * What to store. Null when the host left everything as it was.
     *
     * @param  array<string, mixed>|null  $input
     * @return array<string, mixed>|null
     */
    public static function clean(?array $input): ?array
    {
        $clean = array_filter([
            'enabled' => (bool) ($input['enabled'] ?? false),
            'name' => trim((string) ($input['name'] ?? '')),
            'qualify_count' => isset($input['qualify_count']) ? (int) $input['qualify_count'] : null,
            'format' => $input['format'] ?? null,
            'pairing_strategy' => $input['pairing_strategy'] ?? null,
            'entry' => $input['entry'] ?? null,
            'tiebreakers' => array_values($input['tiebreakers'] ?? []),
        ]);

        if ($clean === []) {
            return null;
        }

        return $clean + [
            'enabled' => false,
            'third_place_match' => (bool) ($input['third_place_match'] ?? false),
            'grand_final_reset' => (bool) ($input['grand_final_reset'] ?? true),
            'auto_generate' => (bool) ($input['auto_generate'] ?? false),
        ];
    }

    /**
     * Why these settings can't run a bracket, by field. Empty when they can.
     *
     * @param  array<string, mixed>|null  $config
     * @return array<string, string>
     */
    public static function problems(OpenPlaySession $session, ?array $config, ?int $maxPlayers): array
    {
        if (empty($config['enabled'])) {
            return [];
        }

        $isSingles = self::isSingles($session);
        $count = (int) ($config['qualify_count'] ?? 0);
        $problems = [];

        if ($count < ($isSingles ? 2 : 4)) {
            $problems['qualify_count'] = $isSingles
                ? 'Send at least 2 players to the playoffs.'
                : 'Send at least 4 players to doubles playoffs, enough for two teams.';
        } elseif (! $isSingles && $count % 2 !== 0) {
            $problems['qualify_count'] = 'Send an even number of players to doubles playoffs, so everyone has a partner.';
        } elseif ($maxPlayers !== null && $count > $maxPlayers) {
            $problems['qualify_count'] = "This group holds {$maxPlayers} players.";
        }

        // Standings of one player each never say who the partners are.
        if (! $isSingles && ! self::hasFixedTeams($session) && empty($config['pairing_strategy'])) {
            $problems['pairing_strategy'] = 'Choose how the playoff partners are made.';
        }

        return $problems;
    }

    /** @return array<string, mixed> */
    public static function config(OpenPlaySession $session, ?OpenPlayGroup $group): array
    {
        $config = $group === null ? $session->playoff_config : $group->playoff_config;

        return is_array($config) ? $config : [];
    }

    /** @return list<string> */
    public static function tiebreakers(?OpenPlayGroup $group): array
    {
        $order = array_values(array_intersect((array) ($group?->playoff_config['tiebreakers'] ?? []), self::TIEBREAKERS));

        return $order === [] ? self::TIEBREAKERS : $order;
    }

    /** Partners who stay together, so the team is what ranks. */
    public static function hasFixedTeams(OpenPlaySession $session): bool
    {
        return ! self::isSingles($session) && $session->team_mode === 'fixed_partners';
    }

    /**
     * Players of different groups meet in one bracket only when the host lets the
     * groups play together.
     */
    public static function canRunSessionWide(OpenPlaySession $session): bool
    {
        return SkillGroups::allowsMixing($session) || ! $session->groups()->exists();
    }

    public static function isSingles(OpenPlaySession $session): bool
    {
        return ($session->play_mode ?? 'doubles') === 'singles';
    }
}
