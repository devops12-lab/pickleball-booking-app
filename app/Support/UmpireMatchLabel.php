<?php

namespace App\Support;

use App\Models\OpenPlayMatch;
use App\Models\OpenPlayParticipant;
use App\Models\TournamentMatch;
use App\Support\Compat\CompetitionView;
use Illuminate\Support\Str;

/**
 * How a match is named to its umpire, in notices and on the umpire page.
 */
class UmpireMatchLabel
{
    public static function number(OpenPlayMatch|TournamentMatch $match): string
    {
        return $match->match_number === null
            ? 'Match'
            : 'Match '.str_pad((string) $match->match_number, 3, '0', STR_PAD_LEFT);
    }

    /**
     * The round, such as "Semifinals", "Round 2" or "Pool A, round 1", with the
     * division of a tournament that has several.
     */
    public static function stage(OpenPlayMatch|TournamentMatch $match): ?string
    {
        $division = $match instanceof TournamentMatch && $match->tournament_category_id !== null
            ? $match->loadMissing('category')->category?->name
            : null;

        return collect([$division, self::round($match)])->filter()->implode(' · ') ?: null;
    }

    private static function round(OpenPlayMatch|TournamentMatch $match): ?string
    {
        if (filled($match->round_name)) {
            return (string) $match->round_name;
        }

        $round = $match->round_number === null ? null : "Round {$match->round_number}";

        if ($match instanceof TournamentMatch && filled($match->pool)) {
            $pool = Str::startsWith(Str::lower($match->pool), ['pool', 'group']) ? $match->pool : "Pool {$match->pool}";

            return $round === null ? $pool : "{$pool}, ".Str::lower($round);
        }

        return $round;
    }

    /**
     * @return array{0: string, 1: string}
     */
    public static function teams(OpenPlayMatch|TournamentMatch $match): array
    {
        if ($match instanceof TournamentMatch) {
            $match->loadMissing(['participant1.user', 'participant1.partner', 'participant2.user', 'participant2.partner']);

            return [
                $match->participant1 === null ? 'To be decided' : CompetitionView::entryName($match->participant1),
                $match->participant2 === null ? 'To be decided' : CompetitionView::entryName($match->participant2),
            ];
        }

        $names = OpenPlayParticipant::query()
            ->with('user:id,name')
            ->whereIn('id', $match->allPlayerIds())
            ->get()
            ->mapWithKeys(fn (OpenPlayParticipant $player): array => [(int) $player->id => (string) ($player->user?->name ?? 'Player')]);

        $team = fn (?array $ids): string => collect($ids ?? [])
            ->map(fn ($id): string => $names[(int) $id] ?? 'Player')
            ->implode(' & ') ?: 'To be decided';

        return [$team($match->team_a), $team($match->team_b)];
    }
}
