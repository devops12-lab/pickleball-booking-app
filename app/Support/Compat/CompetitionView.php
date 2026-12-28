<?php

namespace App\Support\Compat;

use App\Models\Club;
use App\Models\Court;
use App\Models\GeoLocation;
use App\Models\PlayerProfile;
use App\Models\PlayerStatistic;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\Tournament;
use App\Models\TournamentCategory;
use App\Models\TournamentMatch;
use App\Models\TournamentParticipant;
use App\Models\User;
use App\Services\Rankings\RankingSnapshotService;
use App\Support\EventMoneyAccess;
use App\Support\EventPlace;
use App\Support\EventVisibility;
use App\Support\OpenPlay\GameRules;
use App\Support\PublicPlayer;
use App\Support\Tournaments\CourtRules;
use App\Support\Tournaments\DivisionEligibility;
use App\Support\Tournaments\Divisions;
use App\Support\Tournaments\DrawFormats;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Tournament and geographic-ranking contract shapes
 * (packages/api/src/tournament-types.ts and ranking-types.ts).
 *
 * A tournament is hosted by a venue tenant or a community club, but is always
 * played at a venue tenant. The draw lives in tournament_matches; a participant
 * is one singles player or one doubles team.
 */
class CompetitionView
{
    public const MINIMUM_MATCHES = 5;

    /** @var list<string> */
    public const STATUSES = ['registration', 'in_progress', 'completed', 'cancelled'];

    /** @var list<string> */
    public const FORMATS = DrawFormats::ALL;

    /** @var list<string> */
    public const SCOPES = ['barangay', 'city', 'province', 'country', 'global'];

    /** @var array<string, int> */
    private static array $ratingCache = [];

    /**
     * @return array<string, mixed>
     */
    public static function summary(Tournament $tournament, ?int $viewerId = null): array
    {
        $tournament->loadMissing([
            'tenant.venueProfile',
            'venue.venueProfile',
            'participants.user',
            'participants.partner',
            'divisions',
        ]);

        $entries = self::activeEntries($tournament);
        $divisions = Divisions::of($tournament);
        $venue = $tournament->venue ?? $tournament->tenant;
        $host = self::host($tournament, $venue);
        $champion = $tournament->participants->firstWhere('id', $tournament->champion_participant_id);

        return [
            'id' => (string) $tournament->id,
            'slug' => (string) $tournament->slug,
            'name' => (string) $tournament->name,
            'host' => $host,
            'venue' => EventPlace::of($tournament),
            // Null when no venue has to agree to the courts.
            'court_request' => $tournament->court_request_status === null ? null : [
                'status' => (string) $tournament->court_request_status,
                'reason' => $tournament->court_request_reason,
            ],
            'format' => self::format($tournament->format),
            'match_type' => self::matchType($tournament->match_type),
            'status' => self::status($tournament->status),
            'starts_at' => self::iso($tournament->starts_at),
            'ends_at' => $tournament->ends_at === null ? null : self::iso($tournament->ends_at),
            'registration_closes_at' => self::iso(self::registrationClosesAt($tournament)),
            'entries_count' => $entries->count(),
            'capacity' => self::capacity($tournament),
            // With divisions this is the lowest fee, and the next line the highest.
            'entry_fee' => Contract::money($tournament->entry_fee),
            'entry_fee_max' => Contract::money($divisions->max(
                fn (TournamentCategory $division): float => Divisions::fee($tournament, $division),
            ) ?? $tournament->entry_fee),
            'division_names' => $divisions->pluck('name')->all(),
            'champion' => self::entryRef($champion),
            'can_manage' => self::canManage($tournament, $viewerId),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function detail(Tournament $tournament, ?int $viewerId = null): array
    {
        $tournament->loadMissing([
            'tenant.venueProfile',
            'venue.venueProfile',
            'participants.user.playerProfile',
            'participants.partner.playerProfile',
            'matches.participant1.user',
            'matches.participant1.partner',
            'matches.participant2.user',
            'matches.participant2.partner',
            'matches.court',
            'matches.game.court',
            'divisions',
        ]);

        $entries = self::activeEntries($tournament);
        self::loadRatings($entries);
        $entries = $entries
            ->sort(function (TournamentParticipant $a, TournamentParticipant $b) use ($tournament): int {
                $seedA = $a->seed ?? PHP_INT_MAX;
                $seedB = $b->seed ?? PHP_INT_MAX;
                if ($seedA !== $seedB) {
                    return $seedA <=> $seedB;
                }

                return self::entryRating($b, self::entryMatchType($b, $tournament))
                    <=> self::entryRating($a, self::entryMatchType($a, $tournament));
            })
            ->values();
        $divisions = Divisions::of($tournament);
        $scopes = $divisions->mapWithKeys(fn (TournamentCategory $division): array => [
            (int) $division->id => Divisions::scoped($tournament, $division),
        ]);

        $mine = self::myEntry($tournament, $viewerId);
        $block = self::registrationBlock($tournament, $viewerId);
        $venue = $tournament->venue ?? $tournament->tenant;
        $handlesMoney = EventMoneyAccess::canRecord($tournament, $viewerId);
        $canManage = self::canManage($tournament, $viewerId);

        return self::summary($tournament, $viewerId) + [
            'description' => (string) ($tournament->description ?? ''),
            'payment_channels' => Contract::channelsFor($viewerId, Contract::hostPaymentChannels(
                $tournament->host_type,
                (int) $tournament->organizer_id,
                $venue,
            )),
            'game' => self::game($tournament->game),
            'courts' => self::courts($tournament),
            'pools' => $tournament->pools === null ? null : (int) $tournament->pools,
            'entries' => $entries
                ->map(fn (TournamentParticipant $entry): array => self::entry($entry, $tournament, $handlesMoney, $viewerId, $canManage))
                ->all(),
            'matches' => $scopes->isEmpty()
                ? self::matchViews($tournament)
                : $scopes->flatMap(fn (Tournament $scope): array => self::matchViews($scope))->values()->all(),
            'standings' => $scopes->isEmpty()
                ? self::standings($tournament)
                : $scopes->flatMap(fn (Tournament $scope, int $id): array => array_map(
                    fn (array $table): array => $table + ['division_id' => (string) $id],
                    self::standings($scope),
                ))->values()->all(),
            // Divisions are ranked apart, each in its own list below.
            'leaderboard' => $scopes->isEmpty() ? self::tournamentLeaderboard($tournament, $entries) : [],
            'podium' => $scopes->isEmpty() ? self::podium($tournament) : [],
            'divisions' => $divisions
                ->map(fn (TournamentCategory $division): array => self::division($scopes[(int) $division->id], $division, $block, $viewerId))
                ->values()
                ->all(),
            'grand_final_reset' => (bool) ($tournament->grand_final_reset ?? true),
            'court_rules' => $canManage ? self::courtRules($tournament) : null,
            'can_handle_payments' => $handlesMoney,
            'my_entry_id' => $mine === null ? null : (string) $mine->id,
            'can_manage' => $canManage,
            // The venue's owner and managers answer a request for their courts.
            'can_decide_courts' => $tournament->court_request_status === 'pending' && self::canDecideCourts($tournament, $viewerId),
            'visibility' => EventVisibility::of($tournament),
            'updated_at' => CarbonImmutable::now()->toIso8601String(),
            'can_register' => $block === null,
            'register_note' => $mine === null ? $block : null,
            'cancel_reason' => $tournament->cancel_reason,
        ];
    }

    /**
     * A division as its players and organizers see it.
     *
     * @return array<string, mixed>
     */
    private static function division(Tournament $scope, TournamentCategory $division, ?string $block, ?int $viewerId): array
    {
        $entries = self::activeEntries($scope);
        $note = $block ?? self::divisionBlock($scope, $division, $viewerId);

        return [
            'id' => (string) $division->id,
            'name' => (string) $division->name,
            'match_type' => self::matchType($scope->match_type),
            'format' => self::format($scope->format),
            'pools' => $scope->pools,
            'game' => self::game($scope->game),
            'gender_rule' => (string) $division->gender_rule,
            'levels' => $division->levels,
            'min_rating' => $division->min_rating,
            'max_rating' => $division->max_rating,
            'capacity' => Divisions::capacity($division),
            'entry_fee' => Contract::money($scope->entry_fee),
            'grand_final_reset' => (bool) $division->grand_final_reset,
            'status' => self::status($scope->status),
            'cancel_reason' => $division->cancel_reason,
            'entries_count' => $entries->count(),
            'champion' => self::entryRef($entries->firstWhere('id', $division->champion_participant_id)),
            'podium' => self::podium($scope),
            'leaderboard' => self::tournamentLeaderboard($scope, $entries),
            'can_register' => $note === null,
            'register_note' => $note,
        ];
    }

    /** Why the viewer can't enter this division when the tournament itself would take them. */
    public static function divisionBlock(Tournament $scope, TournamentCategory $division, ?int $viewerId): ?string
    {
        if ($division->status === 'cancelled') {
            return 'This division was cancelled.';
        }

        if (self::activeEntries($scope)->count() >= Divisions::capacity($division)) {
            return "{$division->name} is full.";
        }

        $viewer = $viewerId === null ? null : User::query()->with('playerProfile')->find($viewerId);

        return $viewer === null ? null : DivisionEligibility::problem($division, $viewer);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function courtRules(Tournament $tournament): array
    {
        return array_map(fn (array $rule): array => [
            ...$rule,
            'court_id' => (string) $rule['court_id'],
            'division_ids' => array_map('strval', $rule['division_ids']),
        ], $tournament->court_rules ?? []);
    }

    /** Singles or doubles, as the entry's division plays. */
    private static function entryMatchType(TournamentParticipant $entry, Tournament $tournament): string
    {
        return self::matchType(Divisions::find($tournament, $entry->tournament_category_id)?->match_type ?? $tournament->match_type);
    }

    public static function status(mixed $status): string
    {
        return match ((string) $status) {
            'registration', 'registration_open', 'upcoming' => 'registration',
            'in_progress', 'live' => 'in_progress',
            'completed' => 'completed',
            'cancelled' => 'cancelled',
            default => 'registration',
        };
    }

    /**
     * Unified ranked leaderboard across all tournament formats (Single Elimination,
     * Round Robin, and Pool + Knockout) so participating players can inspect
     * their personal stats and overall standings on the tournament page.
     *
     * @param  Collection<int, TournamentParticipant>  $entries
     * @return list<array<string, mixed>>
     */
    private static function tournamentLeaderboard(Tournament $tournament, $entries): array
    {
        $stats = [];
        $knockout = $tournament->matches->where('stage', 'knockout');
        $isDouble = self::isDoubleDraw($knockout);
        $played = $losses = [];

        foreach ($knockout as $match) {
            foreach (array_filter([(int) $match->participant1_id, (int) $match->participant2_id]) as $side) {
                $played[$side] = true;
                $losses[$side] = ($losses[$side] ?? 0) + ($match->winner_id !== null && (int) $match->winner_id !== $side ? 1 : 0);
            }
        }

        foreach ($entries as $entry) {
            $id = (int) $entry->id;
            $stats[$id] = [
                'entry_id' => (string) $id,
                'name' => self::entryName($entry),
                'seed' => $entry->seed !== null ? (int) $entry->seed : null,
                'played' => 0,
                'wins' => 0,
                'losses' => 0,
                'points_for' => 0,
                'points_against' => 0,
                'point_diff' => 0,
                'win_pct' => 0.0,
                'is_champion' => (int) $tournament->champion_participant_id === $id,
                'qualification' => $knockout->isEmpty() && (int) $tournament->champion_participant_id !== $id
                    ? null
                    : self::qualification($tournament, $id, isset($played[$id]), $losses[$id] ?? 0, $isDouble),
            ];
        }

        foreach ($tournament->matches as $match) {
            if ($match->bye || $match->winner_id === null) {
                continue;
            }
            $p1 = $match->participant1_id !== null ? (int) $match->participant1_id : null;
            $p2 = $match->participant2_id !== null ? (int) $match->participant2_id : null;
            $winner = (int) $match->winner_id;

            [$pts1, $pts2] = [0, 0];
            $scoreStr = (string) ($match->score ?? $match->game?->score ?? '');
            if ($scoreStr !== '') {
                foreach (explode(',', $scoreStr) as $gameScore) {
                    if (preg_match('/(\d+)\s*-\s*(\d+)/', $gameScore, $m) === 1) {
                        $pts1 += (int) $m[1];
                        $pts2 += (int) $m[2];
                    }
                }
            }

            if ($p1 !== null && isset($stats[$p1])) {
                $stats[$p1]['played']++;
                if ($winner === $p1) {
                    $stats[$p1]['wins']++;
                } else {
                    $stats[$p1]['losses']++;
                }
                $stats[$p1]['points_for'] += $pts1;
                $stats[$p1]['points_against'] += $pts2;
            }

            if ($p2 !== null && isset($stats[$p2])) {
                $stats[$p2]['played']++;
                if ($winner === $p2) {
                    $stats[$p2]['wins']++;
                } else {
                    $stats[$p2]['losses']++;
                }
                $stats[$p2]['points_for'] += $pts2;
                $stats[$p2]['points_against'] += $pts1;
            }
        }

        $rows = array_values(array_map(function (array $row): array {
            $row['point_diff'] = $row['points_for'] - $row['points_against'];
            $row['win_pct'] = $row['played'] > 0 ? round(($row['wins'] / $row['played']) * 100, 1) : 0.0;

            return $row;
        }, $stats));

        $order = self::leaderboardOrder($tournament);
        usort($rows, fn (array $a, array $b): int => ($order[$a['entry_id']] ?? PHP_INT_MAX) <=> ($order[$b['entry_id']] ?? PHP_INT_MAX)
            ?: $b['wins'] <=> $a['wins']
            ?: $b['point_diff'] <=> $a['point_diff']
            ?: $b['points_for'] <=> $a['points_for']
            ?: ($a['seed'] ?? PHP_INT_MAX) <=> ($b['seed'] ?? PHP_INT_MAX)
            ?: (int) $a['entry_id'] <=> (int) $b['entry_id']);

        foreach ($rows as $idx => &$row) {
            $row['rank'] = $idx + 1;
        }

        return $rows;
    }

    /**
     * What the format itself already decided, before wins and points count: the
     * podium, a round robin's own table, or how far a team went in the knockout.
     *
     * @return array<int|string, int>
     */
    private static function leaderboardOrder(Tournament $tournament): array
    {
        if (self::format($tournament->format) === 'round_robin') {
            $rows = self::standings($tournament)[0]['rows'] ?? [];

            return array_flip(array_column($rows, 'id'));
        }

        $order = [];
        $knockout = $tournament->matches->where('stage', 'knockout');

        if (self::isDoubleDraw($knockout)) {
            $losers = $knockout->where('bracket_side', 'losers');
            $lastLosers = (int) $losers->max('round_number');

            foreach ($losers->whereNotNull('winner_id') as $match) {
                $loserId = self::loserOf($match);

                if ($loserId !== null) {
                    $order[$loserId] = 20 + $lastLosers - (int) $match->round_number;
                }
            }

            foreach ($knockout as $match) {
                foreach (array_filter([$match->participant1_id, $match->participant2_id]) as $id) {
                    $order[(int) $id] ??= 10;
                }
            }

            foreach (self::podium($tournament) as $place) {
                $order[(int) $place['entry']['id']] = $place['position'];
            }

            return $order;
        }

        $lastRound = (int) $knockout->max('round_number');

        foreach ($knockout->sortByDesc('round_number') as $match) {
            foreach (array_filter([$match->participant1_id, $match->participant2_id]) as $id) {
                $order[(int) $id] ??= 10 + $lastRound - (int) $match->round_number;
            }
        }

        foreach (self::podium($tournament) as $place) {
            $order[(int) $place['entry']['id']] = $place['position'];
        }

        return $order;
    }

    /**
     * Where an entry stands: `champion`, `in` (still playing the knockout),
     * or `out`. Nobody has a standing before there is a knockout.
     */
    private static function qualification(Tournament $tournament, int $entryId, bool $isInKnockout, int $losses, bool $isDouble): string
    {
        if ((int) $tournament->champion_participant_id === $entryId) {
            return 'champion';
        }

        // A first loss in a double elimination isn't the end.
        $isOut = ! $isInKnockout
            || $losses >= ($isDouble ? 2 : 1)
            || ($isDouble && $tournament->champion_participant_id !== null);

        return $isOut ? 'out' : 'in';
    }

    public static function format(mixed $format): string
    {
        $format = (string) $format;

        return in_array($format, self::FORMATS, true) ? $format : 'single_elimination';
    }

    public static function matchType(mixed $type): string
    {
        return (string) $type === 'singles' ? 'singles' : 'doubles';
    }

    /**
     * The cap and the time limit are only there when the tournament has one.
     *
     * @return array{target: int, win_by: int, best_of: int, scoring: string, cap?: int, time_limit_minutes?: int}
     */
    public static function game(mixed $game): array
    {
        $stored = is_array($game) ? $game : [];
        $target = (int) ($stored['target'] ?? 11);
        $bestOf = (int) ($stored['best_of'] ?? 1);

        $target = in_array($target, [11, 15, 21], true) ? $target : 11;
        $cap = (int) ($stored['cap'] ?? 0);

        return [
            'target' => $target,
            'win_by' => 2,
            'best_of' => in_array($bestOf, [1, 3], true) ? $bestOf : 1,
            'scoring' => ($stored['scoring'] ?? 'side_out') === 'rally' ? 'rally' : 'side_out',
        ] + array_filter([
            'cap' => GameRules::capProblem($cap, $target) === null ? $cap : 0,
            'time_limit_minutes' => (int) ($stored['time_limit_minutes'] ?? 0),
        ]);
    }

    public static function registrationClosesAt(Tournament $tournament): CarbonImmutable
    {
        return CarbonImmutable::instance($tournament->registration_deadline ?? $tournament->starts_at ?? now());
    }

    public static function capacity(Tournament $tournament): int
    {
        // Seed-era rows have capacity 8 (the column default) but max_teams 32.
        // New rows write both values, so max() still gives the intended field.
        return max((int) ($tournament->capacity ?? 0), (int) ($tournament->max_teams ?? 0), 4);
    }

    /**
     * @return EloquentCollection<int, TournamentParticipant>
     */
    public static function activeEntries(Tournament $tournament): EloquentCollection
    {
        $tournament->loadMissing(['participants.user', 'participants.partner']);

        return $tournament->participants
            ->filter(fn (TournamentParticipant $entry): bool => ($entry->status ?: 'registered') !== 'withdrawn')
            ->values();
    }

    /**
     * @return array<string, mixed>
     */
    public static function entry(
        TournamentParticipant $entry,
        Tournament $tournament,
        bool $organizer = false,
        ?int $viewerId = null,
        bool $canManage = false,
    ): array {
        $isMine = $viewerId !== null
            && in_array($viewerId, [(int) $entry->user_id, (int) $entry->partner_id], true);
        // Whether someone paid is between them and the organizers.
        $seesPayment = $organizer || $canManage || $isMine;

        return [
            'id' => (string) $entry->id,
            'name' => self::entryName($entry),
            'seed' => $entry->seed,
            'players' => collect([$entry->user, $entry->partner])
                ->filter()
                ->map(fn (User $user): array => PublicPlayer::card($user, $canManage || $isMine))
                ->values()
                ->all(),
            'rating' => self::entryRating($entry, self::entryMatchType($entry, $tournament)),
            'division_id' => $entry->tournament_category_id === null ? null : (string) $entry->tournament_category_id,
            'status' => $seesPayment ? ($entry->status ?: 'registered') : 'registered',
            'payment_method' => $seesPayment ? $entry->payment_method : null,
            // The screenshot proves someone's payment, so only the organizers see it.
            'payment_reference' => $organizer ? $entry->payment_reference : null,
            'receipt_url' => $organizer ? $entry->receiptUrl() : null,
            'payment_status' => $seesPayment ? ($entry->payment_status ?: 'none') : 'none',
        ];
    }

    /**
     * The finished tournament's top four: champion, then the finalist and the
     * two semifinal losers (or the next three places in a round robin).
     *
     * @return list<array{position: int, label: string, entry: array{id: string, name: string, seed: int|null}}>
     */
    public static function podium(Tournament $tournament): array
    {
        if (self::status($tournament->status) !== 'completed') {
            return [];
        }

        $championId = (int) ($tournament->champion_participant_id ?? 0);

        if ($championId === 0) {
            return [];
        }

        $entries = self::activeEntries($tournament)
            ->keyBy(fn (TournamentParticipant $entry): int => (int) $entry->id);
        $podium = [];
        $add = function (int $position, int $entryId) use (&$podium, $entries): void {
            $entry = $entries->get($entryId);
            $ref = self::entryRef($entry);

            if ($ref !== null) {
                $podium[] = [
                    'position' => $position,
                    'label' => self::placementLabel($position),
                    'entry' => $ref,
                ];
            }
        };

        $add(1, $championId);

        if (self::format($tournament->format) === 'round_robin') {
            $rows = self::standings($tournament)[0]['rows'] ?? [];

            foreach (array_slice($rows, 1, 3) as $index => $row) {
                $add($index + 2, (int) $row['entry']['id']);
            }

            return $podium;
        }

        $knockout = $tournament->matches->where('stage', 'knockout');

        if (self::isDoubleDraw($knockout)) {
            $losers = $knockout->where('bracket_side', 'losers')->sortByDesc('round_number')->values();
            $fourth = $losers->get(1);
            $places = [
                2 => $tournament->runner_up_participant_id,
                3 => $tournament->third_place_participant_id,
                4 => $fourth === null ? null : self::loserOf($fourth),
            ];

            foreach ($places as $position => $entryId) {
                if ($entryId !== null) {
                    $add($position, (int) $entryId);
                }
            }

            return $podium;
        }

        $finalRound = (int) $knockout->max('round_number');

        if ($finalRound < 1) {
            return $podium;
        }

        $final = $knockout->firstWhere('round_number', $finalRound);

        if ($final !== null) {
            $runnerUpId = (int) $final->participant1_id === $championId
                ? (int) $final->participant2_id
                : (int) $final->participant1_id;

            if ($runnerUpId !== 0) {
                $add(2, $runnerUpId);
            }
        }

        $semiLosers = $knockout
            ->where('round_number', $finalRound - 1)
            ->filter(fn (TournamentMatch $match): bool => $match->winner_id !== null
                && $match->participant1_id !== null
                && $match->participant2_id !== null)
            ->map(function (TournamentMatch $match): int {
                $winnerId = (int) $match->winner_id;

                return (int) $match->participant1_id === $winnerId
                    ? (int) $match->participant2_id
                    : (int) $match->participant1_id;
            })
            ->unique()
            ->sort(function (int $a, int $b) use ($entries): int {
                $entryA = $entries->get($a);
                $entryB = $entries->get($b);

                return ($entryA?->seed ?? PHP_INT_MAX) <=> ($entryB?->seed ?? PHP_INT_MAX)
                    ?: strcmp(
                        $entryA === null ? '' : self::entryName($entryA),
                        $entryB === null ? '' : self::entryName($entryB),
                    );
            })
            ->values();

        foreach ($semiLosers->take(2) as $index => $loserId) {
            $add($index + 3, (int) $loserId);
        }

        return $podium;
    }

    /**
     * @param  Collection<int, TournamentMatch>  $knockout
     */
    private static function isDoubleDraw(Collection $knockout): bool
    {
        return $knockout->contains('bracket_side', 'grand_final');
    }

    private static function loserOf(TournamentMatch $match): ?int
    {
        if ($match->winner_id === null || $match->participant1_id === null || $match->participant2_id === null) {
            return null;
        }

        return (int) ((int) $match->winner_id === (int) $match->participant1_id ? $match->participant2_id : $match->participant1_id);
    }

    private static function placementLabel(int $position): string
    {
        return match ($position) {
            1 => 'Champion',
            2 => '1st runner-up',
            3 => '2nd runner-up',
            4 => '3rd runner-up',
            default => '#'.$position,
        };
    }

    /**
     * @return array{id: string, name: string, seed: int|null}|null
     */
    public static function entryRef(?TournamentParticipant $entry): ?array
    {
        if ($entry === null) {
            return null;
        }

        return [
            'id' => (string) $entry->id,
            'name' => self::entryName($entry),
            'seed' => $entry->seed,
        ];
    }

    public static function entryName(TournamentParticipant $entry): string
    {
        $parts = collect([$entry->user, $entry->partner])
            ->filter()
            ->map(function (User $user): string {
                $name = trim((string) $user->name);
                $first = preg_split('/\s+/', $name)[0] ?? $name;

                return $first !== '' ? $first : $name;
            })
            ->filter()
            ->values()
            ->all();

        return $parts === [] ? 'Entry '.$entry->id : implode(' & ', $parts);
    }

    public static function entryRating(TournamentParticipant $entry, string $type): int
    {
        if ($entry->rating !== null) {
            return (int) $entry->rating;
        }

        $ratings = collect([$entry->user, $entry->partner])
            ->filter()
            ->map(fn (User $user): int => self::ratingFor((int) $user->id, $type))
            ->all();

        return $ratings === []
            ? RatingRules::current()['initial']
            : (int) round(array_sum($ratings) / count($ratings));
    }

    public static function ratingFor(int $userId, string $type): int
    {
        $key = $type.':'.$userId;

        if (array_key_exists($key, self::$ratingCache)) {
            return self::$ratingCache[$key];
        }

        $stat = PlayerStatistic::query()->where('user_id', $userId)->first();

        return self::$ratingCache[$key] = self::statRating($stat, $type);
    }

    private static function statRating(?PlayerStatistic $stat, string $type): int
    {
        $value = $type === 'singles'
            ? ($stat?->singles_rating ?? $stat?->current_rating)
            : ($stat?->doubles_rating ?? $stat?->current_rating);

        return (int) round((float) ($value ?? RatingRules::current()['initial']));
    }

    /**
     * Read the ratings of every entry's players in one go, instead of one by one.
     *
     * @param  EloquentCollection<int, TournamentParticipant>  $entries
     */
    private static function loadRatings(EloquentCollection $entries): void
    {
        $userIds = $entries->whereNull('rating')
            ->flatMap(fn (TournamentParticipant $entry): array => [$entry->user_id, $entry->partner_id])
            ->filter()
            ->map(fn ($id): int => (int) $id)
            ->unique();

        if ($userIds->isEmpty()) {
            return;
        }

        $stats = PlayerStatistic::query()->whereIn('user_id', $userIds->all())->get()->keyBy('user_id');

        foreach ($userIds as $userId) {
            foreach (['singles', 'doubles'] as $type) {
                self::$ratingCache["{$type}:{$userId}"] = self::statRating($stats->get($userId), $type);
            }
        }
    }

    /**
     * @return array<string, string>
     */
    public static function host(Tournament $tournament, ?Tenant $venue = null): array
    {
        if (($tournament->host_type ?: 'venue') === 'community' && $tournament->host_id !== null) {
            $club = Club::query()->find($tournament->host_id);

            if ($club !== null) {
                return ['type' => 'community', 'id' => (string) $club->id, 'name' => (string) $club->name];
            }
        }

        if (($tournament->host_type ?: 'venue') === 'personal' && $tournament->host_id !== null) {
            $organizer = User::query()->find($tournament->host_id);

            return [
                'type' => 'personal',
                'id' => (string) $tournament->host_id,
                'name' => (string) ($organizer?->name ?? 'Organizer'),
            ];
        }

        return [
            'type' => 'venue',
            'id' => (string) ($tournament->host_id ?? $tournament->tenant_id),
            'name' => (string) ($venue?->name ?? 'Venue'),
        ];
    }

    /**
     * @return list<array{id: string, name: string}>
     */
    public static function courts(Tournament $tournament): array
    {
        $ids = is_array($tournament->court_ids)
            ? array_values(array_filter(array_map('intval', $tournament->court_ids)))
            : [];

        if ($ids === []) {
            $ids = Court::query()
                ->where('tenant_id', $tournament->venue_id ?? $tournament->tenant_id)
                ->pluck('id')
                ->map(fn ($id): int => (int) $id)
                ->all();
        }

        if ($ids === []) {
            return [];
        }

        $courts = Court::query()->whereIn('id', $ids)->get()->keyBy('id');

        return collect($ids)
            ->map(fn (int $id): ?array => $courts->has($id)
                ? ['id' => (string) $id, 'name' => (string) $courts[$id]->name]
                : null)
            ->filter()
            ->values()
            ->all();
    }

    public static function canManage(Tournament $tournament, ?int $viewerId): bool
    {
        if ($viewerId === null) {
            return false;
        }

        $user = User::query()->find($viewerId);

        if ($user === null) {
            return false;
        }

        if ((int) $tournament->organizer_id === $viewerId) {
            return true;
        }

        $hostType = $tournament->host_type ?: 'venue';
        $hostId = (int) ($tournament->host_id ?? $tournament->tenant_id);

        if ($hostType === 'community') {
            $club = Club::query()->find($hostId);

            return $club !== null && CommunityView::canManageCommunity($club, $viewerId);
        }

        // Only a venue's own tournament is run by the venue's staff. Any other
        // host just plays on its courts, and its id isn't a venue id.
        return $hostType === 'venue' && self::canManageVenue($hostId, $viewerId);
    }

    public static function canDecideCourts(Tournament $tournament, ?int $viewerId): bool
    {
        return $viewerId !== null && DB::table('tenant_users')
            ->join('roles', 'roles.id', '=', 'tenant_users.role_id')
            ->where('tenant_users.tenant_id', $tournament->tenant_id)
            ->where('tenant_users.user_id', $viewerId)
            ->where('tenant_users.status', 'active')
            ->where(fn ($query) => $query
                ->where('roles.name', 'owner')
                ->orWhere(fn ($staff) => $staff->where('roles.name', 'staff')->where('tenant_users.staff_role', 'manager')))
            ->exists();
    }

    public static function canManageVenue(int $tenantId, int $viewerId): bool
    {
        return DB::table('tenant_users')
            ->join('roles', 'roles.id', '=', 'tenant_users.role_id')
            ->where('tenant_users.tenant_id', $tenantId)
            ->where('tenant_users.user_id', $viewerId)
            ->where('tenant_users.status', 'active')
            ->whereIn('roles.name', ['owner', 'staff'])
            ->exists();
    }

    /**
     * Venues and clubs the viewer runs. A venue hosts at itself; a club uses
     * its home venue, which may still be null. An organizer with neither runs
     * tournaments under their own name.
     *
     * @return list<array{type: string, id: string, name: string, venue_id: string|null}>
     */
    public static function hostOptions(User $user): array
    {
        $venues = Tenant::query()
            ->with(['venueProfile', 'subscription'])
            ->where('slug', '!=', 'platform-admin')
            ->where('status', 'active')
            ->get()
            ->filter(function (Tenant $tenant) use ($user): bool {
                $club = Contract::club($tenant);

                return $club['status'] === 'active'
                    && ! $club['read_only']
                    && self::canManageVenue((int) $tenant->id, (int) $user->id);
            })
            ->map(fn (Tenant $tenant): array => [
                'type' => 'venue',
                'id' => (string) $tenant->id,
                'name' => (string) $tenant->name,
                'venue_id' => (string) $tenant->id,
            ]);

        $communities = Club::query()
            ->where('status', 'active')
            ->get()
            ->filter(fn (Club $club): bool => $user->isOrganizer() && CommunityView::canManageCommunity($club, (int) $user->id))
            ->map(fn (Club $club): array => [
                'type' => 'community',
                'id' => (string) $club->id,
                'name' => (string) $club->name,
                'venue_id' => $club->home_venue_id === null ? null : (string) $club->home_venue_id,
            ]);

        $options = $venues->concat($communities)->values();

        // An organizer with no venue or club still runs tournaments, under their own name.
        if ($options->isEmpty() && $user->canStartClub()) {
            $options->push([
                'type' => 'personal',
                'id' => (string) $user->id,
                'name' => (string) $user->name,
                'venue_id' => null,
            ]);
        }

        return $options->all();
    }

    public static function registrationBlock(Tournament $tournament, ?int $viewerId): ?string
    {
        if (self::status($tournament->status) !== 'registration') {
            return 'Registration is closed.';
        }

        $access = EventVisibility::of($tournament);

        // A visitor who isn't signed in and got this far has the link.
        if ($access !== 'public' && ($access === 'private' || $viewerId !== null) && ! EventVisibility::canOpen($tournament, $viewerId)) {
            return $access === 'private' ? 'This tournament is private.' : "Open the organizer's link to register.";
        }

        if ($tournament->hasOpenCourtRequest()) {
            return $tournament->court_request_status === 'pending'
                ? 'Waiting for the venue to approve the courts. Registration opens after that.'
                : 'The organizer is choosing another time or venue.';
        }

        if (self::canManage($tournament, $viewerId)) {
            return "You're organizing this tournament, so players register for it from their own account.";
        }

        if (self::registrationClosesAt($tournament)->lessThan(CarbonImmutable::now())) {
            return 'Registration has closed.';
        }

        $active = self::activeEntries($tournament);
        $divisions = Divisions::of($tournament);
        $isFull = $divisions->isEmpty()
            ? $active->count() >= self::capacity($tournament)
            : $divisions->every(fn (TournamentCategory $division): bool => $division->status === 'cancelled'
                || $active->where('tournament_category_id', $division->id)->count() >= Divisions::capacity($division));

        if ($isFull) {
            return 'The draw is full.';
        }

        if ($viewerId === null) {
            return 'Sign in to register.';
        }

        if (! PlayerProfile::query()->where('user_id', $viewerId)->exists()) {
            return 'Set up a player profile to register.';
        }

        $mine = $active->first(fn (TournamentParticipant $entry): bool => (int) $entry->user_id === $viewerId
            || (int) $entry->partner_id === $viewerId);

        if ($mine !== null) {
            return $mine->status === 'pending_payment'
                ? 'Your entry is waiting for the organizer to confirm your payment.'
                : "You're registered.";
        }

        return null;
    }

    public static function myEntry(Tournament $tournament, ?int $viewerId): ?TournamentParticipant
    {
        if ($viewerId === null) {
            return null;
        }

        return self::activeEntries($tournament)->first(
            fn (TournamentParticipant $entry): bool => (int) $entry->user_id === $viewerId
                || (int) $entry->partner_id === $viewerId,
        );
    }

    /**
     * The draw, grouped by stage/pool. Round robin has one null pool; pool play
     * has one table per pool letter; knockout matches do not produce tables.
     *
     * @return list<array{pool: string|null, rows: list<array<string, mixed>>}>
     */
    public static function standings(Tournament $tournament): array
    {
        if (self::status($tournament->status) === 'registration') {
            return [];
        }

        $matches = $tournament->matches
            ->filter(fn (TournamentMatch $match): bool => in_array($match->stage, ['round_robin', 'pool'], true))
            ->values();

        if ($matches->isEmpty()) {
            return [];
        }

        $groups = $matches->groupBy(fn (TournamentMatch $match): string => (string) ($match->pool ?? ''));

        return $groups->map(function (Collection $group, string $pool): array {
            $ids = $group
                ->flatMap(fn (TournamentMatch $match): array => array_filter([
                    $match->participant1_id,
                    $match->participant2_id,
                ]))
                ->map(fn ($id): string => (string) $id)
                ->unique()
                ->values();

            $participants = TournamentParticipant::query()
                ->with(['user', 'partner'])
                ->whereIn('id', $ids)
                ->orderByRaw('seed IS NULL, seed ASC')
                ->get()
                ->keyBy(fn (TournamentParticipant $entry): string => (string) $entry->id);

            $ids = $ids
                ->sortBy(fn (string $id): int => $participants[$id]->seed ?? PHP_INT_MAX)
                ->values()
                ->all();

            $results = $group
                ->filter(fn (TournamentMatch $match): bool => $match->winner_id !== null
                    && $match->participant1_id !== null
                    && $match->participant2_id !== null)
                ->map(function (TournamentMatch $match): array {
                    [$first, $second] = self::pointsFromScore($match->score);

                    return [
                        'a' => (string) $match->participant1_id,
                        'b' => (string) $match->participant2_id,
                        'points' => [$first, $second],
                        'winner' => (int) $match->winner_id === (int) $match->participant1_id ? 0 : 1,
                    ];
                })
                ->values()
                ->all();

            return [
                'pool' => $pool === '' ? null : $pool,
                'rows' => collect(self::standingsRows($ids, $results))
                    ->map(fn (array $row): array => $row + [
                        'entry' => self::entryRef($participants[$row['id']] ?? null),
                    ])
                    ->all(),
            ];
        })->values()->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function matchViews(Tournament $tournament): array
    {
        $knockout = $tournament->matches->where('stage', 'knockout');
        $isDouble = self::isDoubleDraw($knockout);
        $knockoutRounds = (int) ($isDouble ? $knockout->where('bracket_side', 'winners') : $knockout)->max('round_number');
        $losersRounds = (int) $knockout->where('bracket_side', 'losers')->max('round_number');

        // Places nobody can reach, and a reset match that wasn't needed, aren't shown.
        $matches = $tournament->matches->where('status', '!=', 'cancelled')->sort(function (TournamentMatch $a, TournamentMatch $b): int {
            $rank = ['pool' => 0, 'round_robin' => 1, 'knockout' => 2];
            $sides = ['winners' => 0, 'losers' => 1, 'grand_final' => 2, 'grand_final_reset' => 3];

            return ($rank[$a->stage] ?? 3) <=> ($rank[$b->stage] ?? 3)
                ?: strcmp((string) ($a->pool ?? ''), (string) ($b->pool ?? ''))
                ?: ($sides[$a->bracket_side] ?? 0) <=> ($sides[$b->bracket_side] ?? 0)
                ?: ((int) $a->round_number <=> (int) $b->round_number)
                ?: ((int) $a->match_number <=> (int) $b->match_number);
        })->values();

        return $matches->map(function (TournamentMatch $match) use ($knockoutRounds, $losersRounds, $isDouble): array {
            $one = $match->participant1;
            $two = $match->participant2;
            $linked = $match->game;
            $hasMatch = ! $match->bye && $one !== null && $two !== null && $linked !== null;
            $winnerSide = $linked?->winner_side === null ? null : (int) $linked->winner_side;

            return [
                'id' => (string) $match->id,
                'stage' => in_array($match->stage, ['pool', 'round_robin', 'knockout'], true) ? $match->stage : 'knockout',
                'round' => (int) $match->round_number,
                'round_name' => $isDouble && $match->stage === 'knockout'
                    ? DrawFormats::doubleRoundName((string) $match->bracket_side, (int) $match->round_number, $knockoutRounds, $losersRounds)
                    : self::roundName((int) $match->round_number, $knockoutRounds, $match->stage),
                'division_id' => $match->tournament_category_id === null ? null : (string) $match->tournament_category_id,
                'bracket_side' => $isDouble && $match->stage === 'knockout' ? (string) $match->bracket_side : null,
                'court_rule_stage' => CourtRules::stageOf($match, $knockoutRounds, $isDouble),
                'pool' => $match->pool,
                'slot' => (int) $match->match_number,
                'entries' => [self::entryRef($one), self::entryRef($two)],
                'bye' => (bool) $match->bye,
                'winner_entry_id' => $match->winner_id === null ? null : (string) $match->winner_id,
                // Where the winner goes next, so a device running the draw offline can move it on.
                'next' => $match->next_match_id === null ? null : [
                    'id' => (string) $match->next_match_id,
                    'side' => (int) $match->next_side === 1 ? 1 : 0,
                ],
                // In a double elimination a first loss leads here.
                'loser_next' => $match->loser_next_match_id === null ? null : [
                    'id' => (string) $match->loser_next_match_id,
                    'side' => (int) $match->loser_next_side === 1 ? 1 : 0,
                ],
                'match' => $hasMatch ? [
                    'id' => (string) $linked->id,
                    'status' => MatchView::status($linked->status),
                    'score' => (string) ($linked->score ?? ''),
                    'winner' => $winnerSide,
                    'court' => $linked->court?->name ?? $match->court?->name,
                    'court_id' => ($linked->court_id ?? $match->court_id) === null ? null : (string) ($linked->court_id ?? $match->court_id),
                ] : null,
            ];
        })->all();
    }

    /**
     * @return array{type: string, area: array{scope: string, id: string, name: string}, ranked: list<array<string, mixed>>, provisional: list<array<string, mixed>>, me: array<string, mixed>|null, minimum_matches: int, my_areas: list<array{scope: string, id: string, name: string}>}
     */
    public static function leaderboard(string $type, string $scope, ?string $areaId, ?int $viewerId): array
    {
        $myAreas = $viewerId === null ? [] : self::homeAreas($viewerId);
        $isGlobal = $scope === 'global';
        $homeArea = collect($myAreas)->firstWhere('scope', $scope);
        $areaId ??= $homeArea['id'] ?? ($scope === 'country' ? 'ph' : null);

        if ($isGlobal) {
            // One board for every country: the global scope has no geo filter,
            // only the shared eligibility and privacy rules.
            $areaId = 'global';
            $area = ['scope' => 'global', 'id' => 'global', 'name' => 'Global'];
        } else {
            $area = $areaId === null ? null : self::area($scope, $areaId);
        }

        $rules = RatingRules::current();
        $initialRating = (int) $rules['initial'];
        $minimum = (int) $rules['minimum_matches'];

        $rows = User::query()
            ->with(['playerProfile', 'statistics'])
            ->where('account_status', 'active')
            // Only people with a rated match can be listed. The viewer always gets their own row.
            ->where(fn ($query) => $query
                ->whereHas('statistics', fn ($stat) => $stat->where($type === 'singles' ? 'singles_matches' : 'doubles_matches', '>', 0))
                ->when($viewerId !== null, fn ($own) => $own->orWhere('users.id', $viewerId)))
            ->where(function ($query): void {
                $query->whereHas('playerProfile')
                    ->orWhere(function ($sub): void {
                        $sub->where(function ($org): void {
                            $org->whereNull('organizer_status')
                                ->orWhere('organizer_status', '!=', 'approved');
                        })->whereDoesntHave('tenantUsers', function ($tu): void {
                            $tu->where('status', 'active')
                                ->whereHas('role', fn ($r) => $r->whereIn('name', ['owner', 'staff', 'organizer', 'admin', 'sysadmin']));
                        });
                    });
            })
            ->get();

        // Every player's place and the platform staff, each looked up once for the whole board.
        $chains = GeoLocation::chains($rows->map(fn (User $user): ?string => $user->playerProfile?->barangay_id)->filter()->all());
        $staffIds = array_flip(TenantUser::query()
            ->whereIn('user_id', $rows->modelKeys())
            ->where('status', 'active')
            ->whereHas('role', fn ($r) => $r->whereIn('name', ['admin', 'sysadmin']))
            ->pluck('user_id')
            ->all());

        $rows = $rows
            ->filter(function (User $user) use ($scope, $areaId, $viewerId, $isGlobal, $chains): bool {
                $profile = $user->playerProfile;

                if ($profile !== null && $profile->visibility === 'private' && (int) $user->id !== $viewerId) {
                    return false;
                }

                $barangayId = $profile?->barangay_id;
                $chain = $barangayId === null ? null : ($chains[$barangayId] ?? null);

                if ($isGlobal) {
                    // Everybody eligible is on the global board, wherever they live.
                    return true;
                }

                if ($scope === 'country' && (string) $areaId === 'ph') {
                    return $chain === null || (string) ($chain['country']->id ?? 'ph') === 'ph';
                }

                return $chain !== null && isset($chain[$scope]) && (string) $chain[$scope]->id === (string) $areaId;
            })
            ->map(function (User $user) use ($type, $initialRating, $rules, $chains, $staffIds): array {
                $profile = $user->playerProfile;
                $stat = $user->statistics;
                $chain = $profile?->barangay_id === null ? null : ($chains[$profile->barangay_id] ?? null);

                // Only rated matches of this format count. Casual games and the
                // other format don't make a player ranked here.
                $rating = $stat === null
                    ? $initialRating
                    : ($stat->{$type.'_rating'} ?? $stat->current_rating ?? $initialRating);
                $games = (int) ($stat?->{$type.'_matches'} ?? 0);
                $status = RatingRules::status($games, $rules);

                return [
                    'rank' => null,
                    'player' => [
                        'id' => (string) $user->id,
                        'name' => (string) $user->name,
                        'city' => $chain === null ? null : $chain['city']->name,
                        'avatar_url' => Contract::avatarUrl($user->avatar),
                        'avatar_style' => isset($staffIds[$user->id]) ? null : Contract::normalizeGender($user->gender),
                        'avatar_frame' => $profile?->avatar_frame,
                    ],
                    'rating' => (int) round((float) $rating),
                    'games' => $games,
                    'wins' => (int) ($stat?->{$type.'_wins'} ?? 0),
                    'losses' => (int) ($stat?->{$type.'_losses'} ?? 0),
                    'provisional' => $status !== 'ranked',
                    'status' => $status,
                    'movement' => null,
                ];
            })
            ->sort(fn (array $a, array $b): int => ($b['rating'] <=> $a['rating'])
                ?: ($b['games'] <=> $a['games'])
                ?: ($b['wins'] <=> $a['wins'])
                ?: strcmp($a['player']['name'], $b['player']['name']))
            ->values();

        // Only ranked players get a place. Provisional players are listed
        // apart, and players with no rated matches aren't listed at all.
        $ranked = $rows
            ->filter(fn (array $row): bool => $row['status'] === 'ranked')
            ->values()
            ->map(function (array $row, int $index): array {
                $row['rank'] = $index + 1;

                return $row;
            });
        $provisional = $rows->filter(fn (array $row): bool => $row['status'] === 'provisional')->values();

        // Snapshot today's board and read back where everyone stood a week ago,
        // so the movement column comes from real rank history.
        $snapshots = app(RankingSnapshotService::class);
        $snapshots->record($type, $scope, (string) $areaId, $ranked);
        $previous = $snapshots->previousRanks($type, $scope, (string) $areaId);

        $ranked = $ranked->map(function (array $row) use ($previous): array {
            $old = $previous[(int) $row['player']['id']] ?? null;

            $row['movement'] = $old === null ? null : $old - (int) $row['rank'];

            return $row;
        });

        // The viewer's own row, ranked or not, so they can see their progress.
        $me = $viewerId === null
            ? null
            : $ranked->first(fn (array $row): bool => (int) $row['player']['id'] === $viewerId)
                ?? $rows->first(fn (array $row): bool => (int) $row['player']['id'] === $viewerId);

        return [
            'type' => $type,
            'area' => $area,
            'ranked' => $ranked->values()->all(),
            'provisional' => $provisional->all(),
            'me' => $me,
            'minimum_matches' => $minimum,
            'my_areas' => $myAreas,
        ];
    }

    /** How many places one level contributes to a location search. */
    private const AREA_SEARCH_LIMIT = 25;

    /**
     * Areas at one level that have at least one player with a rating. `all` returns
     * barangays, cities and provinces in one list, for the location search box.
     *
     * With a query the list is the whole PSGC tree instead: any barangay, city or
     * province whose name matches, whether or not anyone there has a rating yet.
     *
     * @return list<array{scope: string, id: string, name: string}>
     */
    public static function areas(string $scope, string $query = ''): array
    {
        $levels = $scope === 'all' ? ['barangay', 'city', 'province'] : [$scope];
        $query = trim($query);

        if ($query !== '') {
            return self::searchAreas($levels, $query);
        }

        // Resolve each active player's home once, then keep the node id at every level asked for.
        $barangays = PlayerProfile::query()
            ->with('user')
            ->whereNotNull('barangay_id')
            ->get()
            ->filter(fn (PlayerProfile $profile): bool => $profile->user !== null
                && $profile->user->account_status === 'active'
                && $profile->visibility !== 'private')
            ->pluck('barangay_id')
            ->unique();

        $ids = [];
        foreach ($barangays as $barangayId) {
            $chain = GeoLocation::chain($barangayId);

            if ($chain === null) {
                continue;
            }

            foreach ($levels as $level) {
                $node = $chain[$level] ?? null;

                if ($node !== null) {
                    $ids[$level][(string) $node->id] = true;
                }
            }
        }

        $areas = [];
        foreach ($levels as $level) {
            $nodes = GeoLocation::query()
                ->whereIn('id', array_keys($ids[$level] ?? []))
                ->orderBy('name')
                ->get();

            foreach ($nodes as $node) {
                $area = self::areaName($level, (string) $node->id);

                if ($area !== null) {
                    $areas[] = $area;
                }
            }
        }

        return $areas;
    }

    /**
     * Places matching a name search, one level after another so the list stays
     * grouped the way the picker shows it. Parents come along for the label a
     * barangay or city is shown under.
     *
     * @param  list<string>  $levels
     * @return list<array{scope: string, id: string, name: string}>
     */
    private static function searchAreas(array $levels, string $query): array
    {
        // Every word has to appear, in any order: PSGC names run "City of Cebu", and
        // people type "Cebu City". `%` would only turn the search into "match everything".
        $tokens = array_values(array_filter(
            preg_split('/\s+/', str_replace(['%', '\\'], '', $query)) ?: [],
            fn (string $token): bool => $token !== '',
        ));

        if ($tokens === []) {
            return [];
        }

        $areas = [];
        $first = mb_strtolower($tokens[0]);

        foreach ($levels as $level) {
            $nodes = GeoLocation::query()
                ->with('parent')
                ->where('level', $level)
                ->where(function ($builder) use ($tokens): void {
                    foreach ($tokens as $token) {
                        $builder->where('name', 'like', '%'.$token.'%');
                    }
                })
                // Names that start with what was typed come first ("Lapu-Lapu" over "Calapugan").
                ->orderByRaw('case when lower(name) like ? then 0 else 1 end', [$first.'%'])
                ->orderBy('name')
                ->limit(self::AREA_SEARCH_LIMIT)
                ->get();

            foreach ($nodes as $node) {
                $parent = $node->parent;
                $areas[] = [
                    'scope' => $level,
                    'id' => (string) $node->id,
                    'name' => $parent !== null && in_array($level, ['barangay', 'city'], true)
                        ? $node->name.', '.$parent->name
                        : (string) $node->name,
                ];
            }
        }

        return $areas;
    }

    /**
     * @return list<array{scope: string, id: string, name: string}>
     */
    public static function homeAreas(int $userId): array
    {
        $profile = PlayerProfile::query()->where('user_id', $userId)->first();
        $chain = GeoLocation::chain($profile?->barangay_id);

        if ($chain === null) {
            return [];
        }

        return [
            ['scope' => 'barangay', 'id' => (string) $chain['barangay']->id, 'name' => $chain['barangay']->name.', '.$chain['city']->name],
            ['scope' => 'city', 'id' => (string) $chain['city']->id, 'name' => $chain['city']->name.', '.$chain['province']->name],
            ['scope' => 'province', 'id' => (string) $chain['province']->id, 'name' => (string) $chain['province']->name],
            ['scope' => 'country', 'id' => (string) $chain['country']->id, 'name' => (string) $chain['country']->name],
        ];
    }

    /**
     * @return array{scope: string, id: string, name: string}|null
     */
    public static function area(string $scope, string $id): ?array
    {
        return self::areaName($scope, $id);
    }

    /**
     * @return array{scope: string, id: string, name: string}|null
     */
    private static function areaName(string $scope, string $id): ?array
    {
        $node = GeoLocation::query()->find($id);

        if ($node === null || $node->level !== $scope) {
            return null;
        }

        $parent = $node->parent_id === null ? null : GeoLocation::query()->find($node->parent_id);
        $name = match ($scope) {
            'barangay', 'city' => $parent === null ? $node->name : $node->name.', '.$parent->name,
            default => (string) $node->name,
        };

        return ['scope' => $scope, 'id' => (string) $node->id, 'name' => $name];
    }

    /**
     * @param  list<string>  $ids
     * @param  list<array{a: string, b: string, points: array{0: int, 1: int}, winner: int}>  $results
     * @return list<array<string, mixed>>
     */
    private static function standingsRows(array $ids, array $results): array
    {
        $rows = [];

        foreach ($ids as $id) {
            $rows[$id] = [
                'id' => $id,
                'played' => 0,
                'wins' => 0,
                'losses' => 0,
                'points_for' => 0,
                'points_against' => 0,
                'diff' => 0,
            ];
        }

        foreach ($results as $result) {
            if (! isset($rows[$result['a']], $rows[$result['b']])) {
                continue;
            }

            $a = &$rows[$result['a']];
            $b = &$rows[$result['b']];
            $a['played']++;
            $b['played']++;
            $a['points_for'] += $result['points'][0];
            $a['points_against'] += $result['points'][1];
            $b['points_for'] += $result['points'][1];
            $b['points_against'] += $result['points'][0];

            if ($result['winner'] === 0) {
                $a['wins']++;
                $b['losses']++;
            } else {
                $b['wins']++;
                $a['losses']++;
            }

            unset($a, $b);
        }

        foreach ($rows as &$row) {
            $row['diff'] = $row['points_for'] - $row['points_against'];
        }
        unset($row);

        $headToHead = function (string $x, string $y) use ($results): int {
            foreach ($results as $result) {
                if (($result['a'] === $x && $result['b'] === $y) || ($result['a'] === $y && $result['b'] === $x)) {
                    $xWon = ($result['a'] === $x && $result['winner'] === 0)
                        || ($result['b'] === $x && $result['winner'] === 1);

                    return $xWon ? -1 : 1;
                }
            }

            return 0;
        };

        $order = array_flip($ids);
        $list = array_values($rows);
        usort($list, fn (array $x, array $y): int => ($y['wins'] <=> $x['wins'])
            ?: ($y['diff'] <=> $x['diff'])
            ?: ($y['points_for'] <=> $x['points_for'])
            ?: $headToHead($x['id'], $y['id'])
            ?: (($order[$x['id']] ?? 0) <=> ($order[$y['id']] ?? 0)));

        return $list;
    }

    /**
     * @return array{0: int, 1: int}
     */
    private static function pointsFromScore(?string $score): array
    {
        $points = [0, 0];

        if ($score === null || trim($score) === '') {
            return $points;
        }

        foreach (explode(',', $score) as $game) {
            if (preg_match('/(\d+)\s*-\s*(\d+)/', $game, $matches) === 1) {
                $points[0] += (int) $matches[1];
                $points[1] += (int) $matches[2];
            }
        }

        return $points;
    }

    private static function roundName(int $round, int $rounds, string $stage): string
    {
        if ($stage !== 'knockout') {
            return 'Round '.$round;
        }

        return match (true) {
            $round === $rounds => 'Final',
            $round === $rounds - 1 => 'Semifinals',
            $round === $rounds - 2 => 'Quarterfinals',
            default => 'Round '.$round,
        };
    }

    private static function matchStatus(mixed $status): string
    {
        return match ((string) $status) {
            'in_progress' => 'in_progress',
            'completed', 'forfeit' => 'completed',
            'voided', 'cancelled' => 'voided',
            default => 'scheduled',
        };
    }

    private static function iso(mixed $value): string
    {
        return $value === null ? CarbonImmutable::now()->toIso8601String() : CarbonImmutable::instance($value)->toIso8601String();
    }
}
