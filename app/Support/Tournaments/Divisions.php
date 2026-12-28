<?php

namespace App\Support\Tournaments;

use App\Models\Tournament;
use App\Models\TournamentCategory;
use App\Models\TournamentMatch;
use App\Models\TournamentParticipant;
use App\Support\Compat\CompetitionView;
use Illuminate\Database\Eloquent\Collection;

/**
 * The divisions of a tournament. Each has its own entries, draw and champion. A
 * tournament without divisions is one draw, exactly as before.
 */
final class Divisions
{
    public const int MAX = 12;

    /** @var list<string> */
    public const array GENDER_RULES = ['open', 'men', 'women', 'mixed'];

    /** @var array<string, string> */
    public const array GENDER_LABELS = ['open' => 'Open', 'men' => "Men's", 'women' => "Women's", 'mixed' => 'Mixed'];

    /**
     * @return Collection<int, TournamentCategory>
     */
    public static function of(Tournament $tournament): Collection
    {
        return $tournament->loadMissing('divisions')->divisions;
    }

    public static function has(Tournament $tournament): bool
    {
        return self::of($tournament)->isNotEmpty();
    }

    /** The division a match or an entry belongs to, or null when there is only one draw. */
    public static function find(Tournament $tournament, int|string|null $id): ?TournamentCategory
    {
        return $id === null || $id === '' ? null : self::of($tournament)->firstWhere('id', (int) $id);
    }

    public static function status(Tournament $tournament, TournamentCategory $division): string
    {
        return in_array($division->status, ['completed', 'cancelled'], true)
            ? (string) $division->status
            : CompetitionView::status($tournament->status);
    }

    public static function fee(Tournament $tournament, ?TournamentCategory $division): float
    {
        return (float) ($division?->entry_fee ?? $tournament->entry_fee ?? 0);
    }

    public static function capacity(TournamentCategory $division): int
    {
        return max(2, (int) ($division->capacity ?? 0));
    }

    /**
     * The division as a tournament of its own, so the views that describe a draw
     * work for one division too. Only for reading: never save it.
     */
    public static function scoped(Tournament $tournament, TournamentCategory $division): Tournament
    {
        $tournament->loadMissing(['participants', 'matches']);

        $scoped = clone $tournament;
        $scoped->forceFill([
            'format' => $division->format,
            'match_type' => $division->match_type,
            'game' => $division->game ?? $tournament->game,
            'pools' => $division->pools,
            'capacity' => self::capacity($division),
            'max_teams' => self::capacity($division),
            'entry_fee' => self::fee($tournament, $division),
            'grand_final_reset' => $division->grand_final_reset,
            'status' => self::status($tournament, $division),
            'champion_participant_id' => $division->champion_participant_id,
            'runner_up_participant_id' => $division->runner_up_participant_id,
            'third_place_participant_id' => $division->third_place_participant_id,
        ])->syncOriginal();
        $scoped->setRelation('divisions', new Collection);
        $scoped->setRelation('participants', $tournament->participants
            ->filter(fn (TournamentParticipant $entry): bool => (int) $entry->tournament_category_id === (int) $division->id)
            ->values());
        $scoped->setRelation('matches', $tournament->matches
            ->filter(fn (TournamentMatch $match): bool => (int) $match->tournament_category_id === (int) $division->id)
            ->values());

        return $scoped;
    }
}
