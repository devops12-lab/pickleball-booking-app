<?php

namespace App\Services\Events;

use App\Enums\MatchLifecycleStatus;
use App\Models\Court;
use App\Models\EventReport;
use App\Models\OpenPlayGroup;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Models\Tournament;
use App\Models\TournamentFeePayment;
use App\Models\TournamentMatch;
use App\Models\User;
use App\Services\OpenPlay\GroupStandings;
use App\Services\OpenPlay\LeaderboardService;
use App\Services\OpenPlay\PlayoffBracketEngine;
use App\Support\Compat\CompetitionView;
use App\Support\Compat\Contract;
use App\Support\EventMoneyAccess;
use App\Support\Events\EventRef;
use App\Support\EventVisibility;
use App\Support\OpenPlay\SessionPaymentsView;
use App\Support\PublicPlayer;
use Carbon\CarbonInterface;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

/**
 * The final report of a finished event. It is saved once, and built again only
 * when a corrected result changes what it says.
 */
class EventReports
{
    public function __construct(
        private readonly LeaderboardService $leaderboard,
        private readonly GroupStandings $groupStandings,
        private readonly PlayoffBracketEngine $brackets,
    ) {}

    public static function isFinished(OpenPlaySession|Tournament $event): bool
    {
        return $event instanceof Tournament
            ? CompetitionView::status($event->status) === 'completed'
            : Contract::openPlayStatus($event) === 'completed';
    }

    public function of(OpenPlaySession|Tournament $event): EventReport
    {
        $key = ['event_type' => EventVisibility::typeOf($event), 'event_id' => $event->id];
        $stamp = $this->stamp($event);
        $report = EventReport::query()->where($key)->first();

        if ($report !== null && $report->results_stamp === $stamp) {
            return $report;
        }

        // Through JSON, so a fresh report and a stored one compare the same.
        $data = json_decode((string) json_encode($event instanceof Tournament ? $this->tournament($event) : $this->session($event)), true);

        if ($report === null) {
            // Two people can open a new report at the same moment.
            return EventReport::query()->createOrFirst($key, ['data' => $data, 'results_stamp' => $stamp, 'generated_at' => now(), 'version' => 1]);
        }

        // MySQL keeps JSON keys in its own order, so compare without order.
        $report->update(Arr::sortRecursive($report->data) === Arr::sortRecursive($data)
            ? ['results_stamp' => $stamp]
            : ['data' => $data, 'results_stamp' => $stamp, 'version' => $report->version + 1, 'corrected_at' => now()]);

        return $report;
    }

    /**
     * The report as one person may read it. Players who limited their profile
     * keep only a first name, and money is for whoever handles it.
     *
     * @return array<string, mixed>
     */
    public function view(OpenPlaySession|Tournament $event, ?int $viewerId): array
    {
        $report = $this->of($event);
        $data = $report->data;
        $canManage = EventRef::canManage($event, $viewerId);

        if (! $event instanceof Tournament) {
            $users = User::query()->with('playerProfile')->whereIn('id', array_filter(array_column($data['people'], 'user_id')))->get()->keyBy('id');
            $data['people'] = array_map(function (array $person) use ($users, $canManage, $viewerId): array {
                $user = $person['user_id'] === null ? null : $users->get($person['user_id']);

                return [
                    'group' => $person['group'],
                    'is_guest' => $person['is_guest'],
                    ...($user === null
                        ? ['id' => '', 'name' => $person['name'], 'avatar_url' => null, 'avatar_style' => null, 'avatar_frame' => null, 'profile_open' => false]
                        : PublicPlayer::card($user, $canManage || (int) $user->id === $viewerId)),
                ];
            }, $data['people']);
        }

        return [
            ...$data,
            // An empty list would arrive as [], not as an object.
            'people' => (object) ($data['people'] ?? []),
            'event_type' => $report->event_type,
            'event_id' => (string) $report->event_id,
            'name' => EventRef::name($event),
            'link' => EventRef::link($event),
            'version' => $report->version,
            'generated_at' => $report->generated_at->toIso8601String(),
            'corrected_at' => $report->corrected_at?->toIso8601String(),
            'can_manage' => $canManage,
            'payments' => EventMoneyAccess::canRecord($event, $viewerId) ? $this->payments($event) : null,
        ];
    }

    /** Changes whenever a result, a match or an entry of the event does. */
    private function stamp(OpenPlaySession|Tournament $event): string
    {
        $matches = $event instanceof Tournament
            ? TournamentMatch::query()->where('tournament_id', $event->id)->orderBy('id')->get(['id', 'score', 'winner_id', 'status', 'court_id', 'version'])
            : OpenPlayMatch::query()->where('open_play_session_id', $event->id)->orderBy('id')->get(['id', 'score', 'winner_side', 'status', 'court_id', 'version', 'open_play_group_id']);

        return hash('sha256', $matches->map(fn ($match): string => json_encode($match->getAttributes()))->implode('|')
            .'#'.json_encode([$event->starts_at, $event->ends_at, $event->getAttributes()['status']]));
    }

    /**
     * @return array<string, mixed>
     */
    private function session(OpenPlaySession $session): array
    {
        $session->load(['participants.user.playerProfile', 'courts', 'groups', 'matches.gameMatch']);
        $groups = $session->groups->keyBy('id');
        $played = $session->matches
            ->filter(fn (OpenPlayMatch $match): bool => $match->status === MatchLifecycleStatus::Completed && ! $match->is_bye)
            ->sortBy(fn (OpenPlayMatch $match): array => [$match->ended_at?->getTimestamp() ?? PHP_INT_MAX, (int) $match->id])
            ->values();
        $inMatches = $played->flatMap(fn (OpenPlayMatch $match): array => $match->allPlayerIds())->map(fn ($id): int => (int) $id)->unique();
        $people = $session->participants->filter(fn (OpenPlayParticipant $row): bool => $inMatches->contains((int) $row->id)
            || in_array($row->status, [...OpenPlayParticipant::SEATED, 'no_show'], true));
        $boards = GroupStandings::forStaffAndPlayers($this->groupStandings->boards($session));
        $overall = $this->leaderboard->entries($session)
            ->filter(fn (array $row): bool => $people->contains('id', (int) $row['participant_id']))
            ->values();

        $history = $played->map(fn (OpenPlayMatch $match): array => [
            'id' => (string) $match->id,
            'round' => $match->round_number === null ? null : (int) $match->round_number,
            'label' => $match->stage === 'playoff' ? (string) ($match->round_name ?: 'Playoffs') : null,
            'group' => $groups->get($match->open_play_group_id)?->name,
            'court_id' => $match->court_id === null ? null : (string) $match->court_id,
            'sides' => [$this->side($match->team_a), $this->side($match->team_b)],
            'score' => $match->score,
            'winner_side' => $match->winner_side === null ? null : (int) $match->winner_side,
            'started_at' => $match->started_at?->toIso8601String(),
            'ended_at' => $match->ended_at?->toIso8601String(),
        ])->all();

        return [
            'summary' => [
                ...$this->times($session, $played),
                'participants' => $people->count(),
                'checked_in' => $people->whereNotNull('checked_in_at')->count(),
                'no_shows' => $people->where('status', 'no_show')->count(),
                'matches' => $played->count(),
                'cancelled_matches' => $session->matches->filter(fn (OpenPlayMatch $match): bool => in_array($match->status, [MatchLifecycleStatus::Cancelled, MatchLifecycleStatus::Voided], true))->count(),
                'rounds' => (int) $played->where('stage', '!=', 'playoff')->max('round_number'),
                'groups' => $groups->sortBy('sort_order')->map(fn (OpenPlayGroup $group): string => (string) $group->name)->values()->all(),
                'is_ranked' => (bool) $session->is_ranked,
            ],
            'people' => $people->mapWithKeys(fn (OpenPlayParticipant $row): array => [(string) $row->id => [
                'user_id' => $row->user_id === null ? null : (int) $row->user_id,
                'name' => (string) ($row->user?->name ?? 'Player'),
                'is_guest' => $row->isGuest(),
                'group' => $groups->get($row->open_play_group_id)?->name,
            ]])->all(),
            'winners' => $this->sessionWinners($session, $boards, $overall),
            'standings' => $boards === []
                ? [['name' => null, 'rows' => $overall->map(fn (array $row): array => $this->stats($row, [(string) $row['participant_id']]))->all()]]
                : array_map(fn (array $board): array => [
                    'name' => $board['name'],
                    'rows' => $board['teams'] !== []
                        ? array_map(fn (array $row): array => $this->stats($row, $this->participantsOf($row['players'], $session), $row['name']), $board['teams'])
                        : array_map(fn (array $row): array => $this->stats($row, [(string) $row['participant_id']]), $board['players']),
                ], $boards),
            'player_stats' => $overall->map(fn (array $row): array => $this->stats($row, [(string) $row['participant_id']]))->all(),
            'matches' => $history,
            'courts' => $this->courts($session->courts, $history),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function tournament(Tournament $tournament): array
    {
        $detail = CompetitionView::detail($tournament);
        $tournament->load(['matches.court', 'matches.game', 'divisions']);
        $names = $tournament->participants->mapWithKeys(fn ($entry): array => [(int) $entry->id => CompetitionView::entryName($entry)]);
        $divisionNames = $tournament->divisions->pluck('name', 'id');
        $played = $tournament->matches
            ->filter(fn (TournamentMatch $match): bool => ! $match->bye && $match->winner_id !== null)
            ->sortBy(fn (TournamentMatch $match): array => [$match->game?->ended_at?->getTimestamp() ?? PHP_INT_MAX, (int) $match->id])
            ->values();
        $history = $played->map(fn (TournamentMatch $match): array => [
            'id' => (string) $match->id,
            'round' => $match->round_number === null ? null : (int) $match->round_number,
            'label' => $match->round_name,
            'group' => $divisionNames->get($match->tournament_category_id),
            'court_id' => $match->court_id === null ? null : (string) $match->court_id,
            'sides' => array_map(fn (?int $id): array => ['ids' => [], 'name' => (string) ($names->get((int) $id) ?? 'Entry')], [$match->participant1_id, $match->participant2_id]),
            'score' => $match->score,
            'winner_side' => (int) $match->winner_id === (int) $match->participant1_id ? 0 : 1,
            'started_at' => $match->game?->started_at?->toIso8601String(),
            'ended_at' => $match->game?->ended_at?->toIso8601String(),
        ])->all();
        $row = fn (array $line): array => $this->stats([...$line, 'games' => $line['played']], [], $line['name']);
        $divisions = $detail['divisions'];
        $podium = fn (array $places, ?string $group): array => array_map(fn (array $place): array => [
            'place' => $place['position'],
            'label' => $place['label'],
            'group' => $group,
            'ids' => [],
            'name' => (string) $place['entry']['name'],
        ], $places);

        return [
            'summary' => [
                ...$this->times($tournament, $played->map(fn (TournamentMatch $match) => $match->game)->filter()),
                'participants' => count(EventRef::playerIds($tournament)),
                'entries' => count($detail['entries']),
                'checked_in' => null,
                'no_shows' => null,
                'matches' => $played->count(),
                'cancelled_matches' => $tournament->matches->where('status', 'voided')->count(),
                'rounds' => (int) $played->max('round_number'),
                'groups' => array_column($divisions, 'name'),
                'is_ranked' => true,
            ],
            'people' => [],
            'winners' => $divisions === []
                ? $podium($detail['podium'], null)
                : array_merge(...array_map(fn (array $division): array => $podium($division['podium'], $division['name']), $divisions)),
            'standings' => $divisions === []
                ? [['name' => null, 'rows' => array_map($row, $detail['leaderboard'])]]
                : array_map(fn (array $division): array => ['name' => $division['name'], 'rows' => array_map($row, $division['leaderboard'])], $divisions),
            'player_stats' => [],
            'matches' => $history,
            'courts' => $this->courts(Court::query()->whereIn('id', [...($tournament->court_ids ?? []), ...$played->pluck('court_id')->filter()])->orderBy('id')->get(), $history),
        ];
    }

    /**
     * How long the event ran, from its first match to its last result. An event
     * without timed matches shows the hours it was booked for.
     *
     * @param  Collection<int, mixed>  $played  Anything with `started_at` and `ended_at`.
     * @return array{started_at: string|null, ended_at: string|null, duration_minutes: int|null}
     */
    private function times(OpenPlaySession|Tournament $event, Collection $played): array
    {
        $first = $played->pluck('started_at')->filter()->min() ?? $event->starts_at;
        $last = $played->pluck('ended_at')->filter()->max() ?? $event->ends_at;

        return [
            'started_at' => $first?->toIso8601String(),
            'ended_at' => $last?->toIso8601String(),
            'duration_minutes' => $first instanceof CarbonInterface && $last instanceof CarbonInterface && $last->greaterThan($first)
                ? (int) round($first->diffInMinutes($last))
                : null,
        ];
    }

    /**
     * Playoff champions first; a group without playoffs is won by whoever leads it.
     *
     * @param  list<array<string, mixed>>  $boards
     * @param  Collection<int, array<string, mixed>>  $overall
     * @return list<array<string, mixed>>
     */
    private function sessionWinners(OpenPlaySession $session, array $boards, Collection $overall): array
    {
        $bracketOf = function (?OpenPlayGroup $group) use ($session): array {
            $podium = $this->brackets->bracketPayload($session, $group)['podium'];

            return collect(['first' => 'Champion', 'second' => 'Runner-up', 'third' => 'Third place'])
                ->filter(fn (string $label, string $place): bool => $podium[$place] !== null)
                ->map(fn (string $label, string $place): array => [
                    'place' => ['first' => 1, 'second' => 2, 'third' => 3][$place],
                    'label' => $label,
                    'group' => $group?->name,
                    'ids' => array_column($podium[$place]['members'], 'participant_id'),
                    'name' => null,
                ])
                ->values()
                ->all();
        };
        $sessionWide = $bracketOf(null);
        $leader = fn (array $row, ?string $group, array $ids, ?string $name): ?array => ($row['games'] ?? $row['wins'] + $row['losses']) > 0
            ? ['place' => 1, 'label' => 'First place', 'group' => $group, 'ids' => $ids, 'name' => $name]
            : null;

        if ($boards === []) {
            $first = $overall->first();

            return $sessionWide !== []
                ? $sessionWide
                : array_values(array_filter([$first === null ? null : $leader($first, null, [(string) $first['participant_id']], null)]));
        }

        $winners = [];

        foreach ($boards as $board) {
            $group = $board['group_id'] === null ? null : $session->groups->firstWhere('id', (int) $board['group_id']);
            $podium = $group === null ? [] : $bracketOf($group);

            if ($podium !== [] || ($group === null && $sessionWide !== [])) {
                $winners = [...$winners, ...$podium];

                continue;
            }

            $team = $board['teams'][0] ?? null;
            $player = $board['players'][0] ?? null;
            $winners[] = match (true) {
                $team !== null => $leader($team, $group?->name, $this->participantsOf($team['players'], $session), $team['name']),
                $player !== null => $leader($player, $group?->name, [(string) $player['participant_id']], null),
                default => null,
            };
        }

        // One bracket across the groups has a champion of its own.
        return array_values(array_filter([...$sessionWide, ...$winners]));
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<string>  $ids
     * @return array<string, mixed>
     */
    private function stats(array $row, array $ids, ?string $name = null): array
    {
        $wins = (int) $row['wins'];
        $losses = (int) $row['losses'];
        $games = (int) ($row['games'] ?? $wins + $losses);

        return [
            'ids' => $ids,
            'name' => $name,
            'games' => $games,
            'wins' => $wins,
            'losses' => $losses,
            'win_pct' => $games > 0 ? round($wins / $games * 100, 1) : 0,
            'points_for' => (int) $row['points_for'],
            'points_against' => (int) $row['points_against'],
            'point_diff' => (int) $row['points_for'] - (int) $row['points_against'],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $players  As `QueueView::player` gives them.
     * @return list<string>
     */
    private function participantsOf(array $players, OpenPlaySession $session): array
    {
        $keys = array_column($players, 'id');

        return $session->participants
            ->filter(fn (OpenPlayParticipant $row): bool => in_array($row->playerKey(), $keys, true))
            ->map(fn (OpenPlayParticipant $row): string => (string) $row->id)
            ->values()
            ->all();
    }

    /**
     * @param  array<int, int|string>|null  $team
     * @return array{ids: list<string>, name: null}
     */
    private function side(?array $team): array
    {
        return ['ids' => array_map('strval', array_values($team ?? [])), 'name' => null];
    }

    /**
     * @param  Collection<int, Court>  $courts
     * @param  list<array<string, mixed>>  $matches
     * @return list<array<string, mixed>>
     */
    private function courts(Collection $courts, array $matches): array
    {
        $byCourt = collect($matches)->groupBy('court_id');

        return $courts->map(function (Court $court) use ($byCourt): array {
            $here = $byCourt->get((string) $court->id, collect());

            return [
                'id' => (string) $court->id,
                'name' => (string) $court->name,
                'matches' => $here->count(),
                // Only matches with a start and an end can be timed.
                'minutes' => (int) round($here
                    ->filter(fn (array $match): bool => $match['started_at'] !== null && $match['ended_at'] !== null)
                    ->sum(fn (array $match): float => max(0, strtotime($match['ended_at']) - strtotime($match['started_at'])) / 60)),
            ];
        })->values()->all();
    }

    /**
     * @return array<string, string|int>
     */
    private function payments(OpenPlaySession|Tournament $event): array
    {
        if (! $event instanceof Tournament) {
            return SessionPaymentsView::summary($event);
        }

        $payments = TournamentFeePayment::query()->with('refunds')->where('tournament_id', $event->id)->get();
        $confirmed = $payments->where('status', 'confirmed');
        $refunded = (float) $confirmed->sum(fn (TournamentFeePayment $payment): float => (float) $payment->refunds->sum('amount'));

        return [
            'collected' => Contract::money((float) $confirmed->sum('amount') - $refunded),
            'refunded' => Contract::money($refunded),
            'waiting' => Contract::money((float) $payments->where('status', 'pending')->sum('amount')),
            'waiting_count' => $payments->where('status', 'pending')->count(),
        ];
    }
}
