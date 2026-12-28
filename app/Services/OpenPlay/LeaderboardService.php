<?php

namespace App\Services\OpenPlay;

use App\Enums\ParticipantState;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Support\Compat\QueueView;
use App\Support\OpenPlay\GroupPlayoffs;
use App\Support\OpenPlay\StandingsTally;
use Illuminate\Support\Collection;

/**
 * Single source of truth for the Open Play leaderboard.
 *
 * One entry per registered participant (never only the ones with matches).
 * Points, tie-breakers and playoff qualification come from session config.
 */
class LeaderboardService
{
    public const DEFAULT_WIN_POINTS = 3;

    public const DEFAULT_LOSS_POINTS = 0;

    public const DEFAULT_PER_PAGE = 25;

    /** @var list<string> */
    public const DEFAULT_ORDER = ['points', 'wins', 'win_pct', 'point_diff', 'points_for'];

    public const MAX_PER_PAGE = 100;

    /**
     * Filters a caller may ask for.
     *
     * @var list<string>
     */
    public const FILTERS = [
        'all',
        'winners',
        'losses',
        'playing',
        'waiting',
        'qualified',
        'eliminated',
        'withdrawn',
    ];

    /**
     * Columns a caller may sort by.
     *
     * @var list<string>
     */
    public const SORTS = ['rank', 'points', 'wins', 'losses', 'win_pct', 'games', 'name'];

    public function __construct(private readonly GroupStandings $groupStandings) {}

    /**
     * Build the paged leaderboard for one session.
     *
     * @param  array{filter?: string, search?: string, sort?: string, direction?: string, page?: int, per_page?: int}  $options
     * @return array<string, mixed>
     */
    public function build(OpenPlaySession $session, array $options = []): array
    {
        $filter = $this->normalizeFilter($options['filter'] ?? 'all');
        $search = trim((string) ($options['search'] ?? ''));
        $requestedSort = (string) ($options['sort'] ?? 'rank');
        $sort = in_array($requestedSort, self::SORTS, true) ? $requestedSort : 'rank';

        $requestedDirection = (string) ($options['direction'] ?? '');
        $direction = in_array($requestedDirection, ['asc', 'desc'], true)
            ? $requestedDirection
            : ($sort === 'name' ? 'asc' : 'desc');
        $perPage = min(self::MAX_PER_PAGE, max(1, (int) ($options['per_page'] ?? self::DEFAULT_PER_PAGE)));
        $page = max(1, (int) ($options['page'] ?? 1));

        $boards = $this->groupStandings->boards($session);
        $entries = $this->entries($session, $boards);

        $counts = [];
        foreach (self::FILTERS as $key) {
            $counts[$key] = $entries->filter(fn (array $e): bool => $this->matchesFilter($e, $key))->count();
        }

        $visible = $entries->filter(fn (array $e): bool => $this->matchesFilter($e, $filter));

        if ($search !== '') {
            $needle = mb_strtolower($search);
            $visible = $visible->filter(
                fn (array $e): bool => str_contains(mb_strtolower((string) $e['player']['name']), $needle),
            );
        }

        // The rank is already final, so filters and searches never change it.
        $visible = $sort === 'rank'
            ? $visible->sortBy('rank')->values()
            : $this->sortEntries($visible->values(), $sort, $direction);
        $total = $visible->count();
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = min($page, $lastPage);

        $rows = $visible->forPage($page, $perPage)->values()->all();

        return [
            'session_id' => (string) $session->id,
            'entries' => $rows,
            'groups' => GroupStandings::forStaffAndPlayers($boards),
            'meta' => [
                'total' => $total,
                'page' => $page,
                'per_page' => $perPage,
                'last_page' => $lastPage,
                'filter' => $filter,
                'search' => $search,
                'sort' => $sort,
                'direction' => $direction,
                'counts' => $counts,
                'leader' => $entries->first() === null ? null : [
                    'participant_id' => $entries->first()['participant_id'],
                    'name' => $entries->first()['player']['name'],
                ],
                'config' => $this->config($session),
            ],
        ];
    }

    /**
     * All participants of the session, ranked.
     *
     * @param  list<array<string, mixed>>|null  $boards  The group standings, when already counted.
     * @return Collection<int, array<string, mixed>>
     */
    public function entries(OpenPlaySession $session, ?array $boards = null): Collection
    {
        $session->loadMissing('participants.user.playerProfile');

        $config = $this->config($session);
        $tallies = StandingsTally::qualifying($session);

        $rows = $session->participants
            ->whereNotIn('status', ['requested', 'declined'])
            ->map(function (OpenPlayParticipant $participant) use ($tallies, $config): array {
                $id = (int) $participant->id;
                $tally = $tallies[$id] ?? ['wins' => 0, 'losses' => 0, 'points_for' => 0, 'points_against' => 0];
                $wins = $tally['wins'];
                $losses = $tally['losses'];
                $games = $wins + $losses > 0 ? $wins + $losses : (int) $participant->games_played;
                $status = $this->status($participant);

                return [
                    'participant_id' => (string) $participant->id,
                    'player' => QueueView::player($participant),
                    'rank' => 0,
                    'points' => $wins * $config['win_points'] + $losses * $config['loss_points'],
                    'games' => $games,
                    'wins' => $wins,
                    'losses' => $losses,
                    'win_pct' => $games > 0 ? round($wins / $games * 100, 1) : 0.0,
                    'points_for' => $tally['points_for'],
                    'points_against' => $tally['points_against'],
                    'point_diff' => $tally['points_for'] - $tally['points_against'],
                    'status' => $status,
                    'status_label' => $this->statusLabel($participant, $status),
                ];
            })
            ->values();

        $ranked = $this->sortEntries($rows, 'rank', 'desc', $config['tie_breakers'])
            ->values()
            ->map(function (array $entry, int $index): array {
                $entry['rank'] = $index + 1;

                return $entry;
            });

        return $this->withGroupRank($boards ?? $this->groupStandings->boards($session), $this->withPlayoffStatus($session, $ranked, $config));
    }

    /**
     * Where each player stands in their own skill group. This list compares everyone,
     * so it never decides a group's playoffs.
     *
     * @param  list<array<string, mixed>>  $boards
     * @param  Collection<int, array<string, mixed>>  $ranked
     * @return Collection<int, array<string, mixed>>
     */
    private function withGroupRank(array $boards, Collection $ranked): Collection
    {
        $places = [];

        foreach ($boards as $board) {
            foreach ($board['players'] as $row) {
                if (! $row['has_moved']) {
                    $places[$row['participant_id']] = ['group_id' => $board['group_id'], 'group_rank' => $row['rank']];
                }
            }
        }

        return $ranked->map(fn (array $entry): array => $entry + ($places[$entry['participant_id']] ?? ['group_id' => null, 'group_rank' => null]));
    }

    /**
     * Ranking rule. A server-side order that never depends on the caller.
     *
     * @param  Collection<int, array<string, mixed>>  $entries
     * @param  list<string>  $tieBreakers
     * @return Collection<int, array<string, mixed>>
     */
    public function sortEntries(Collection $entries, string $sort, string $direction, array $tieBreakers = self::DEFAULT_ORDER): Collection
    {
        $comparable = match ($sort) {
            'points' => ['points', 'wins', 'win_pct'],
            'wins' => ['wins', 'win_pct', 'points'],
            'losses' => ['losses', 'points', 'wins'],
            'win_pct' => ['win_pct', 'wins', 'points'],
            'games' => ['games', 'wins', 'points'],
            'name' => ['name'],
            default => $tieBreakers,
        };

        return $entries->sort(function (array $a, array $b) use ($comparable, $sort, $direction): int {
            foreach ($comparable as $key) {
                $left = $key === 'name' ? mb_strtolower((string) $a['player']['name']) : ($a[$key] ?? 0);
                $right = $key === 'name' ? mb_strtolower((string) $b['player']['name']) : ($b[$key] ?? 0);

                if ($left === $right) {
                    continue;
                }

                $result = $left <=> $right;

                // The default board reads best-to-worst; an explicit column can go either way.
                $flip = $sort === 'rank' ? true : $direction === 'desc';

                return $flip ? -$result : $result;
            }

            return (int) $a['participant_id'] <=> (int) $b['participant_id'];
        });
    }

    /**
     * Points and qualification rules for a session.
     *
     * @return array{win_points: int, loss_points: int, playoff_slots: int|null, tie_breakers: list<string>}
     */
    public function config(OpenPlaySession $session): array
    {
        $scoring = is_array($session->scoring_config) ? $session->scoring_config : [];
        $progression = is_array($session->progression_config) ? $session->progression_config : [];
        $playoffConfig = is_array($session->playoff_config) ? $session->playoff_config : [];

        $slots = $progression['playoff_slots'] ?? null;
        if (($slots === null || (int) $slots <= 0) && ! empty($playoffConfig['enabled']) && GroupPlayoffs::canRunSessionWide($session)) {
            $slots = $playoffConfig['qualify_count'] ?? null;
        }

        // The same order decides who reaches the playoffs.
        $tiebreakers = empty($playoffConfig['tiebreakers'])
            ? self::DEFAULT_ORDER
            : QualificationService::resolveTiebreakers($playoffConfig);

        return [
            'win_points' => (int) ($scoring['win_points'] ?? self::DEFAULT_WIN_POINTS),
            'loss_points' => (int) ($scoring['loss_points'] ?? self::DEFAULT_LOSS_POINTS),
            'playoff_slots' => is_numeric($slots) && (int) $slots > 0 ? (int) $slots : null,
            'tie_breakers' => $tiebreakers,
        ];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $ranked
     * @param  array{playoff_slots: int|null}  $config
     * @return Collection<int, array<string, mixed>>
     */
    private function withPlayoffStatus(OpenPlaySession $session, Collection $ranked, array $config): Collection
    {
        $slots = $config['playoff_slots'];

        // Once the host froze the standings, that list is final.
        $frozen = $session->qualificationSnapshots()->whereNull('open_play_group_id')->latest('id')->first()?->qualified_ids;
        $frozenIds = is_array($frozen) ? array_map('intval', $frozen) : null;
        $place = 0;

        return $ranked->map(function (array $entry) use ($slots, $frozenIds, &$place): array {
            // Someone who left doesn't take a playoff place.
            $hasLeft = $entry['status'] === 'withdrawn';
            $place += $hasLeft ? 0 : 1;

            $qualified = match (true) {
                $frozenIds !== null => in_array((int) $entry['participant_id'], $frozenIds, true),
                $slots === null => null,
                default => ! $hasLeft && $place <= $slots,
            };

            $entry['qualified'] = $qualified;
            $entry['eliminated'] = $qualified === null ? null : ! $qualified;

            return $entry;
        });
    }

    private function status(OpenPlayParticipant $participant): string
    {
        return match ($participant->participant_state) {
            ParticipantState::Waiting, ParticipantState::Reserved, ParticipantState::Called => 'waiting',
            ParticipantState::OnCourt, ParticipantState::Playing => 'playing',
            ParticipantState::Resting => 'resting',
            ParticipantState::Withdrawn => 'withdrawn',
            ParticipantState::CheckedOut => 'completed',
            default => 'active',
        };
    }

    private function statusLabel(OpenPlayParticipant $participant, string $status): string
    {
        return match ($status) {
            'waiting' => 'Waiting',
            'playing' => 'Playing',
            'resting' => 'Sitting out',
            'withdrawn' => 'Withdrawn',
            'completed' => 'Completed',
            default => 'Active',
        };
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    private function matchesFilter(array $entry, string $filter): bool
    {
        return match ($filter) {
            'winners' => $entry['wins'] > 0,
            'losses' => $entry['losses'] > 0,
            'playing' => $entry['status'] === 'playing',
            'waiting' => $entry['status'] === 'waiting',
            'qualified' => $entry['qualified'] === true,
            'eliminated' => $entry['eliminated'] === true,
            'withdrawn' => $entry['status'] === 'withdrawn',
            default => true,
        };
    }

    private function normalizeFilter(string $filter): string
    {
        return in_array($filter, self::FILTERS, true) ? $filter : 'all';
    }
}
