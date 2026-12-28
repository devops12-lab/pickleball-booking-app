<?php

namespace App\Services\OpenPlay;

use App\Enums\ParticipantState;
use App\Models\OpenPlayGroup;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Support\Compat\QueueView;
use App\Support\OpenPlay\GroupPlayoffs;
use App\Support\OpenPlay\StandingsTally;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

/**
 * Standings inside one skill group, or of the fixed teams of a session without groups.
 *
 * Only finished matches count, and each counts for the group it was played in. A player
 * who moves on keeps their old results there and starts fresh in the new group.
 *
 * Order: win rate, wins, point difference, points scored, then the matches the tied
 * players or teams played against each other. A host can reorder these per group.
 */
class GroupStandings
{
    /**
     * Every group's standings, or the teams' when the session has fixed partners.
     *
     * @return list<array<string, mixed>>
     */
    public function boards(OpenPlaySession $session): array
    {
        $groups = app(SkillGroups::class)->of($session);

        if ($groups->isEmpty()) {
            $teams = GroupPlayoffs::hasFixedTeams($session) ? $this->teams($session, null) : [];

            return $teams === [] ? [] : [[
                'group_id' => null,
                'name' => 'Teams',
                'stage' => $session->competitionStage()->value,
                'tie_breakers' => GroupPlayoffs::tiebreakers(null),
                'teams' => $teams,
                'players' => [],
            ]];
        }

        return $groups->map(fn (OpenPlayGroup $group): array => [
            'group_id' => (string) $group->id,
            'name' => $group->name,
            'stage' => $group->competitionStage()->value,
            'tie_breakers' => GroupPlayoffs::tiebreakers($group),
            'teams' => GroupPlayoffs::hasFixedTeams($session) ? $this->teams($session, $group) : [],
            'players' => $this->players($session, $group),
        ])->values()->all();
    }

    /**
     * Boards without the ids they were counted with.
     *
     * @param  list<array<string, mixed>>  $boards
     * @return list<array<string, mixed>>
     */
    public static function forStaffAndPlayers(array $boards): array
    {
        $withoutIds = fn (array $row): array => Arr::except($row, ['ids', 'can_qualify']);

        return array_map(fn (array $board): array => [
            ...$board,
            'teams' => array_map($withoutIds, $board['teams']),
            'players' => array_map($withoutIds, $board['players']),
        ], $boards);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function players(OpenPlaySession $session, OpenPlayGroup $group): array
    {
        $session->loadMissing('participants.user.playerProfile');
        $matches = $this->matches($session, $group);
        $tallies = StandingsTally::count($matches);

        $rows = $session->participants
            ->filter(fn (OpenPlayParticipant $p): bool => isset($tallies[(int) $p->id])
                || ((int) $p->open_play_group_id === (int) $group->id && ! in_array($p->status, [...OpenPlayParticipant::NOT_IN, 'waitlisted', 'no_show'], true)))
            ->map(fn (OpenPlayParticipant $p): array => [
                'participant_id' => (string) $p->id,
                'player' => QueueView::player($p),
                'ids' => [(int) $p->id],
                'has_moved' => (int) $p->open_play_group_id !== (int) $group->id,
                'can_qualify' => $this->canQualify($session, $group, $p),
                ...self::stats($tallies[(int) $p->id] ?? null),
            ])
            ->values()
            ->all();

        return $this->finish($session, $group, $rows, $matches, 1);
    }

    /**
     * Fixed teams, from the matches both partners played on the same side.
     *
     * @return list<array<string, mixed>>
     */
    public function teams(OpenPlaySession $session, ?OpenPlayGroup $group): array
    {
        $session->loadMissing('participants.user.playerProfile');
        $people = $session->participants->keyBy('id');
        $matches = $this->matches($session, $group);
        $tallies = StandingsTally::teams($matches);

        $rows = $session->teams()
            ->where('is_playoff_team', false)
            ->with('members')
            ->orderBy('id')
            ->get()
            ->map(function ($team) use ($session, $group, $people, $tallies): ?array {
                $ids = $team->members->map(fn ($member): int => (int) $member->open_play_participant_id)->sort()->values()->all();
                $members = collect($ids)->map(fn (int $id): ?OpenPlayParticipant => $people->get($id))->filter()->values();
                $tally = $tallies[implode('-', $ids)] ?? null;
                $isHere = $group === null || $members->every(fn (OpenPlayParticipant $p): bool => (int) $p->open_play_group_id === (int) $group->id);

                return $members->count() !== 2 || ($tally === null && ! $isHere) ? null : [
                    'team_id' => (string) $team->id,
                    'name' => (string) $team->name,
                    'players' => $members->map(fn (OpenPlayParticipant $p): array => QueueView::player($p))->all(),
                    'ids' => $ids,
                    'has_moved' => ! $isHere,
                    'can_qualify' => $members->every(fn (OpenPlayParticipant $p): bool => $this->canQualify($session, $group, $p)),
                    ...self::stats($tally),
                ];
            })
            ->filter()
            ->values()
            ->all();

        return $this->finish($session, $group, $rows, $matches, 2);
    }

    /**
     * Put rows in order. Rows that stay level after every rule share no advantage:
     * the earlier registration goes first, so the order never jumps around.
     *
     * @param  list<array<string, mixed>>  $rows  Each with its participant `ids`.
     * @param  list<string>  $order
     * @param  Collection<int, OpenPlayMatch>  $matches
     * @return list<array<string, mixed>>
     */
    public function rank(array $rows, array $order, Collection $matches): array
    {
        if (count($rows) < 2) {
            return $rows;
        }

        if ($order === []) {
            usort($rows, fn (array $a, array $b): int => $a['ids'] <=> $b['ids']);

            return $rows;
        }

        $key = array_shift($order);
        $values = $key === 'head_to_head'
            ? $this->headToHead($rows, $matches)
            : array_map(fn (array $row): float => (float) $row[$key], $rows);

        $blocks = [];

        foreach ($rows as $index => $row) {
            $blocks[(string) $values[$index]][] = $row;
        }

        uksort($blocks, fn ($a, $b): int => (float) $b <=> (float) $a);

        return array_merge(...array_map(fn (array $block): array => $this->rank($block, $order, $matches), array_values($blocks)));
    }

    /**
     * Wins minus losses in the matches the tied rows played against each other.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  Collection<int, OpenPlayMatch>  $matches
     * @return list<int>
     */
    private function headToHead(array $rows, Collection $matches): array
    {
        $values = array_fill(0, count($rows), 0);

        foreach ($matches as $match) {
            if ($match->winner_side === null) {
                continue;
            }

            $sides = array_map(
                fn (?array $team): array => array_keys(array_filter(
                    $rows,
                    fn (array $row): bool => array_diff($row['ids'], array_map('intval', $team ?? [])) === [],
                )),
                [$match->team_a, $match->team_b],
            );

            if ($sides[0] === [] || $sides[1] === []) {
                continue;
            }

            foreach ($sides as $side => $indexes) {
                foreach ($indexes as $index) {
                    $values[$index] += (int) $match->winner_side === $side ? 1 : -1;
                }
            }
        }

        return $values;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  Collection<int, OpenPlayMatch>  $matches
     * @return list<array<string, mixed>>
     */
    private function finish(OpenPlaySession $session, ?OpenPlayGroup $group, array $rows, Collection $matches, int $size): array
    {
        $config = $group === null ? [] : GroupPlayoffs::config($session, $group);
        $frozen = $group === null ? null : $session->qualificationSnapshots()->where('open_play_group_id', $group->id)->latest('id')->first()?->qualified_ids;
        $places = empty($config['enabled']) ? null : intdiv((int) ($config['qualify_count'] ?? 0), $size);
        $place = 0;
        $ranked = [];

        foreach ($this->rank($rows, GroupPlayoffs::tiebreakers($group), $matches) as $index => $row) {
            $place += $row['can_qualify'] ? 1 : 0;
            $row['rank'] = $index + 1;
            // Once the host locks the standings, that list is final.
            $row['qualified'] = match (true) {
                $frozen !== null => array_diff($row['ids'], array_map('intval', $frozen)) === [],
                $places === null => null,
                default => $row['can_qualify'] && $place <= $places,
            };
            $ranked[] = $row;
        }

        return $ranked;
    }

    /** @return Collection<int, OpenPlayMatch> */
    private function matches(OpenPlaySession $session, ?OpenPlayGroup $group): Collection
    {
        return StandingsTally::qualifyingMatches($session)
            ->when($group !== null, fn ($query) => $query->where('open_play_group_id', $group->id))
            ->get(['id', 'team_a', 'team_b', 'score', 'winner_side']);
    }

    private function canQualify(OpenPlaySession $session, ?OpenPlayGroup $group, OpenPlayParticipant $participant): bool
    {
        $isHere = $group === null || (int) $participant->open_play_group_id === (int) $group->id;
        $hasNotArrived = $session->status->isActive()
            && (int) $participant->games_played === 0
            && in_array($participant->participant_state, [ParticipantState::Registered, ParticipantState::Waitlisted], true);

        return $isHere
            && ! $hasNotArrived
            && ! in_array($participant->status, [...OpenPlayParticipant::NOT_IN, 'no_show', 'waitlisted'], true)
            && $participant->participant_state !== ParticipantState::Withdrawn;
    }

    /**
     * @param  array{wins: int, losses: int, points_for: int, points_against: int}|null  $tally
     * @return array<string, int|float>
     */
    private static function stats(?array $tally): array
    {
        $tally ??= ['wins' => 0, 'losses' => 0, 'points_for' => 0, 'points_against' => 0];
        $games = $tally['wins'] + $tally['losses'];

        return [
            'games' => $games,
            'wins' => $tally['wins'],
            'losses' => $tally['losses'],
            'win_pct' => $games > 0 ? round($tally['wins'] / $games * 100, 1) : 0.0,
            'points_for' => $tally['points_for'],
            'points_against' => $tally['points_against'],
            'point_diff' => $tally['points_for'] - $tally['points_against'],
        ];
    }
}
