<?php

namespace App\Services\OpenPlay;

use App\Enums\ParticipantState;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Models\OpenPlayTeam;
use Illuminate\Support\Collection;

/**
 * Partners who stay together for a whole session. The host makes the pairs, and
 * every way of matching asks here, so no format can split them up.
 */
class FixedPairs
{
    public static function applies(OpenPlaySession $session): bool
    {
        return $session->team_mode === 'fixed_partners' && ($session->play_mode ?? 'doubles') !== 'singles';
    }

    /**
     * The pairs with both partners among these players, oldest first. Someone who got a
     * new partner after theirs left counts with the new one only.
     *
     * @param  iterable<int, int>  $participantIds
     * @return list<list<int>>
     */
    public static function among(OpenPlaySession $session, iterable $participantIds): array
    {
        $present = array_flip([...$participantIds]);
        $taken = [];
        $pairs = [];

        $teams = $session->teams()->where('is_playoff_team', false)->with('members')->orderByDesc('id')->get();

        foreach ($teams as $team) {
            $ids = $team->members->map(fn ($member): int => (int) $member->open_play_participant_id)->sort()->values()->all();

            if (count($ids) !== 2 || array_diff_key(array_flip($ids), $present) !== [] || array_intersect($ids, $taken) !== []) {
                continue;
            }

            $taken = [...$taken, ...$ids];
            array_unshift($pairs, $ids);
        }

        return $pairs;
    }

    /**
     * The pairs with both partners waiting, in the order they play next.
     *
     * @param  Collection<int, OpenPlayParticipant>  $line
     * @return list<list<int>>
     */
    public static function inLine(OpenPlaySession $session, Collection $line): array
    {
        $place = $line->values()->mapWithKeys(fn (OpenPlayParticipant $p, int $index): array => [(int) $p->id => $index])->all();
        $pairs = self::among($session, array_keys($place));
        usort($pairs, fn (array $a, array $b): int => min($place[$a[0]], $place[$a[1]]) <=> min($place[$b[0]], $place[$b[1]]));

        return $pairs;
    }

    /**
     * Players with a spot who have nobody to play with yet.
     *
     * @return Collection<int, OpenPlayParticipant>
     */
    public static function withoutPartner(OpenPlaySession $session): Collection
    {
        if (! self::applies($session)) {
            return collect();
        }

        $seated = $session->participants()
            ->whereIn('status', ['registered', 'checked_in'])
            ->with('user.playerProfile')
            ->orderBy('id')
            ->get()
            ->reject(fn (OpenPlayParticipant $p): bool => in_array($p->participant_state, [ParticipantState::Withdrawn, ParticipantState::CheckedOut], true));
        $paired = array_merge([], ...self::among($session, $seated->map(fn (OpenPlayParticipant $p): int => (int) $p->id)));

        return $seated->reject(fn (OpenPlayParticipant $p): bool => in_array((int) $p->id, $paired, true))->values();
    }

    /** Make one pair. The caller holds the session's lock and has checked both players. */
    public static function make(OpenPlaySession $session, int $one, int $two, ?string $name = null, ?int $seed = null): OpenPlayTeam
    {
        $team = OpenPlayTeam::query()->create([
            'open_play_session_id' => $session->id,
            'name' => $name ?? self::nextName($session),
            'seed' => $seed,
        ]);
        $team->members()->createMany([['open_play_participant_id' => $one], ['open_play_participant_id' => $two]]);

        return $team;
    }

    /**
     * Pair everyone who has no partner: the strongest with the weakest, and never
     * across skill groups. With an odd number, the last one to join is left over.
     *
     * @return Collection<int, OpenPlayTeam>
     */
    public static function pairRest(OpenPlaySession $session): Collection
    {
        $hasGroups = $session->groups()->exists();

        return self::withoutPartner($session)
            // Someone in no group yet could still land in any of them.
            ->reject(fn (OpenPlayParticipant $p): bool => $hasGroups && $p->open_play_group_id === null)
            ->groupBy(fn (OpenPlayParticipant $p): int => $hasGroups ? (int) $p->open_play_group_id : 0)
            ->flatMap(function (Collection $players) use ($session): array {
                $ranked = $players
                    ->take($players->count() - $players->count() % 2)
                    ->sortBy([
                        fn (OpenPlayParticipant $a, OpenPlayParticipant $b): int => self::strength($b) <=> self::strength($a),
                        fn (OpenPlayParticipant $a, OpenPlayParticipant $b): int => (int) $a->id <=> (int) $b->id,
                    ])
                    ->values();

                return array_map(
                    fn (int $i): OpenPlayTeam => self::make($session, (int) $ranked[$i]->id, (int) $ranked[$ranked->count() - 1 - $i]->id),
                    $ranked->isEmpty() ? [] : range(0, intdiv($ranked->count(), 2) - 1),
                );
            })
            ->values();
    }

    /** @return array{0: int, 1: float} Level first, then rating. No level counts as the middle. */
    private static function strength(OpenPlayParticipant $participant): array
    {
        $level = array_search(SkillGroups::level($participant), SkillGroups::LEVELS, true);

        return [$level === false ? 2 : (int) $level, (float) ($participant->skill_rating ?? 0)];
    }

    private static function nextName(OpenPlaySession $session): string
    {
        $names = $session->teams()->pluck('name')->flip();

        for ($number = $names->count() + 1; $names->has("Team {$number}"); $number++);

        return "Team {$number}";
    }
}
