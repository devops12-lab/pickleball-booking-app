<?php

namespace App\Support\OpenPlay;

use App\Enums\CompetitionStage;
use App\Enums\ParticipantState;
use App\Models\GameMatch;
use App\Models\OpenPlayCourtAllocation;
use App\Models\OpenPlayGroup;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Services\OpenPlay\CourtAllocator;
use App\Services\OpenPlay\GroupStandings;
use App\Services\OpenPlay\LeaderboardService;
use App\Services\OpenPlay\PlayoffBracketEngine;
use App\Services\OpenPlay\SkillGroups;
use App\Support\Compat\Contract;
use App\Support\EventPlace;
use App\Support\PublicPlayer;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

/**
 * Sanitized public payload for the live viewing page.
 *
 * Strips sensitive data (fairness scores, contact details, limited profiles) while
 * preserving the live scoring experience for spectators.
 */
class PublicBoardView
{
    private const RESULTS = 20;

    public function __construct(
        private readonly CourtAllocator $courtAllocator,
        private readonly LeaderboardService $leaderboardService,
    ) {}

    /**
     * Build the public live view payload.
     *
     * @return array<string, mixed>
     */
    public function build(OpenPlaySession $session, bool $showQueue = true): array
    {
        $session->loadMissing([
            'participants.user.playerProfile',
            'courts',
            'court',
            'tenant.venueProfile',
            'organizerClub',
        ]);

        $people = $session->participants
            ->mapWithKeys(function (OpenPlayParticipant $participant): array {
                $card = PublicPlayer::card($participant->user);

                // The id only serves the link to a profile anyone may open.
                return [(int) $participant->id => ['id' => $card['profile_open'] ? $card['id'] : ''] + $card];
            });
        $allocations = $this->courtAllocator->getCourtStatus($session);

        return [
            'updated_at' => now()->toIso8601String(),
            'session' => $this->sessionInfo($session),
            'courts' => $this->liveCourts($allocations, $people),
            'up_next' => $this->upNext($session, $allocations, $people),
            'queue' => $showQueue ? $this->publicQueue($session, $people) : null,
            'standings' => $this->publicStandings($session, $people),
            'standings_rule' => $this->leaderboardService->config($session),
            'group_standings' => $this->groupStandings($session, $people),
            'recent_results' => $this->recentResults($session, $people),
            'playoffs' => $this->playoffs($session, $people),
            'group_playoffs' => app(SkillGroups::class)->of($session)
                ->filter(fn (OpenPlayGroup $group): bool => in_array($group->competitionStage(), [CompetitionStage::Playoffs, CompetitionStage::Completed], true))
                ->map(fn (OpenPlayGroup $group): array => $this->playoffs($session, $people, $group))
                ->values()
                ->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function sessionInfo(OpenPlaySession $session): array
    {
        $organizer = Contract::organizerRef(
            (string) $session->organizer_type,
            (int) $session->organizer_id,
            $session->tenant,
            $session->organizerClub,
        );
        $courts = $session->courts->isNotEmpty() ? $session->courts : collect([$session->court])->filter();

        return [
            'id' => (string) $session->id,
            'title' => (string) $session->title,
            'description' => (string) ($session->description ?? ''),
            'host' => ['type' => $organizer['type'], 'name' => $organizer['name'], 'logo_url' => $organizer['logo_url']],
            'venue' => Arr::only(EventPlace::of($session), ['name', 'city']),
            'court_names' => $courts->pluck('name')->map(fn ($name): string => (string) $name)->values()->all(),
            'is_over' => $session->status->isTerminal(),
            'status' => $session->status->value,
            'status_label' => $session->status->label(),
            'competition_stage' => $session->competitionStage()->value,
            'play_mode' => $session->play_mode ?? 'doubles',
            'starts_at' => $session->starts_at?->toIso8601String(),
            'ends_at' => $session->ends_at?->toIso8601String(),
            'participant_count' => $session->participants
                ->whereIn('status', OpenPlayParticipant::SEATED)
                ->count(),
            'is_live' => $session->status->isActive(),
        ];
    }

    /**
     * @param  Collection<int, OpenPlayCourtAllocation>  $allocations
     * @param  Collection<int, array<string, mixed>>  $people
     * @return list<array<string, mixed>>
     */
    private function liveCourts(Collection $allocations, Collection $people): array
    {
        $games = GameMatch::query()
            ->whereIn('id', $allocations->pluck('currentMatch.match_id')->filter())
            ->get(['id', 'score'])
            ->keyBy('id');

        $byCourtName = $allocations->sortBy(
            fn (OpenPlayCourtAllocation $allocation): string => (string) $allocation->court?->name,
            SORT_NATURAL,
        );

        return $byCourtName->map(function (OpenPlayCourtAllocation $allocation) use ($games, $people): array {
            $match = $allocation->currentMatch;

            return [
                'court_name' => (string) ($allocation->court?->name ?? 'Court'),
                'status' => $allocation->status->value,
                'current_match' => $match === null ? null : $this->teams($match, $people) + [
                    // The umpire's running score until the match has a final one.
                    'score' => $match->score ?: ($games->get($match->match_id)?->score ?: null),
                    'status' => $match->status->value,
                    'round_name' => $match->round_name,
                    'started_at' => $match->started_at?->toIso8601String(),
                ],
            ];
        })->values()->all();
    }

    /**
     * @param  Collection<int, OpenPlayCourtAllocation>  $allocations
     * @param  Collection<int, array<string, mixed>>  $people
     * @return list<array<string, mixed>>
     */
    private function upNext(OpenPlaySession $session, Collection $allocations, Collection $people): array
    {
        $stage = $session->competitionStage();

        if ($stage === CompetitionStage::Completed) {
            return [];
        }

        // A match that already sits on a court is the present match, not an upcoming one.
        $onCourtMatchIds = $allocations
            ->pluck('current_match_id')
            ->filter()
            ->map(fn ($id): int => (int) $id)
            ->all();

        $query = $session->matches()
            ->whereIn('status', ['generated', 'reserved', 'called', 'court_assigned', 'ready'])
            ->whereNotIn('id', $onCourtMatchIds);

        if ($stage === CompetitionStage::Playoffs) {
            $query
                ->where('stage', 'playoff')
                ->where('is_bye', false)
                ->orderByRaw('case when queued_next_at is null then 1 else 0 end')
                ->orderBy('queued_next_at')
                ->orderBy('round_number')
                ->orderBy('slot_index');
        } else {
            $query
                ->where(function ($q): void {
                    $q->where('stage', 'qualifying')->orWhereNull('stage')
                        // One group can be in its playoffs while the others play on.
                        ->orWhere(fn ($playoff) => $playoff->whereNotNull('open_play_group_id')->where('is_bye', false));
                })
                // A match called while every court was busy goes first.
                ->orderByRaw('case when queued_next_at is null then 1 else 0 end')
                ->orderBy('queued_next_at')
                ->orderBy('created_at');
        }

        return $query
            ->get()
            ->filter(fn (OpenPlayMatch $match): bool => ! empty($match->team_a) && ! empty($match->team_b))
            ->take(8)
            ->map(fn (OpenPlayMatch $match) => $this->teams($match, $people) + [
                'round_name' => $match->round_name,
                'status' => $match->status->value,
            ])
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $people
     * @return array{count: int, names: list<string>, players: list<array<string, mixed>>}
     */
    private function publicQueue(OpenPlaySession $session, Collection $people): array
    {
        $waiting = $session->participants
            ->where('participant_state', ParticipantState::Waiting)
            ->sortBy('queue_since')
            ->map(fn (OpenPlayParticipant $participant): array => $people[(int) $participant->id])
            ->values();

        return [
            'count' => $waiting->count(),
            'names' => $waiting->pluck('name')->all(),
            'players' => $waiting->all(),
        ];
    }

    /**
     * The same ranking the host sees, so both boards always agree.
     *
     * @param  Collection<int, array<string, mixed>>  $people
     * @return list<array<string, mixed>>
     */
    private function publicStandings(OpenPlaySession $session, Collection $people): array
    {
        $isPlaying = $session->participants
            ->whereNotIn('status', [...OpenPlayParticipant::NOT_IN, 'waitlisted', 'no_show'])
            ->keyBy(fn (OpenPlayParticipant $participant): int => (int) $participant->id);

        return $this->leaderboardService->entries($session)
            ->filter(fn (array $entry): bool => $entry['wins'] + $entry['losses'] > 0
                || $isPlaying->has((int) $entry['participant_id']))
            ->values()
            ->map(fn (array $entry, int $index): array => [
                'rank' => $index + 1,
                'name' => $people[(int) $entry['participant_id']]['name'],
                'player' => $people[(int) $entry['participant_id']],
                'games' => $entry['games'],
                'wins' => $entry['wins'],
                'losses' => $entry['losses'],
                'points_for' => $entry['points_for'],
                'points_against' => $entry['points_against'],
                'point_diff' => $entry['point_diff'],
                'qualified' => $entry['qualified'],
            ])
            ->all();
    }

    /**
     * Each skill group's own standings, with limited profiles hidden.
     *
     * @param  Collection<int, array<string, mixed>>  $people
     * @return list<array<string, mixed>>
     */
    private function groupStandings(OpenPlaySession $session, Collection $people): array
    {
        $rows = fn (array $rows): array => array_map(function (array $row) use ($people): array {
            $players = array_map(fn (int $id): array => $people->get($id) ?? PublicPlayer::card(null), $row['ids']);

            return ['players' => $players] + Arr::except($row, ['ids', 'player', 'name', 'team_id', 'participant_id', 'can_qualify']);
        }, $rows);

        return array_map(fn (array $board): array => [
            ...$board,
            'teams' => $rows($board['teams']),
            'players' => $rows($board['players']),
        ], app(GroupStandings::class)->boards($session));
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $people
     * @return list<array<string, mixed>>
     */
    private function recentResults(OpenPlaySession $session, Collection $people): array
    {
        return $session->matches()
            ->where('status', 'completed')
            ->where(fn ($query) => $query->where('is_bye', false)->orWhereNull('is_bye'))
            ->with('court:id,name')
            ->orderByDesc('ended_at')
            ->orderByDesc('id')
            ->limit(self::RESULTS)
            ->get()
            ->map(fn (OpenPlayMatch $match): array => $this->teams($match, $people) + [
                'score' => $match->score,
                'winner_side' => $match->winner_side,
                'round_name' => $match->round_name,
                'court_name' => $match->court?->name,
                'ended_at' => $match->ended_at?->toIso8601String(),
            ])
            ->values()
            ->all();
    }

    /**
     * The bracket without account ids, and with limited profiles hidden.
     *
     * @param  Collection<int, array<string, mixed>>  $people
     * @return array<string, mixed>
     */
    private function playoffs(OpenPlaySession $session, Collection $people, ?OpenPlayGroup $group = null): array
    {
        $hide = function (mixed $value) use (&$hide, $people): mixed {
            if (! is_array($value)) {
                return $value;
            }

            if (! array_key_exists('members', $value)) {
                return array_map($hide, $value);
            }

            $members = array_map(
                fn (array $member): array => ['participant_id' => $member['participant_id']]
                    + collect($people->get((int) $member['participant_id']) ?? PublicPlayer::card(null))->except('id')->all(),
                $value['members'],
            );

            // Team names are built from full names.
            $hasLimitedProfile = in_array(false, array_column($members, 'profile_open'), true);

            return [
                'name' => $hasLimitedProfile ? implode(' & ', array_column($members, 'name')) : $value['name'],
                'members' => $members,
            ] + $value;
        };

        return $hide(app(PlayoffBracketEngine::class)->bracketPayload($session, $group));
    }

    /**
     * Names stay as plain lists for apps that were opened before players had
     * their own cards here.
     *
     * @param  Collection<int, array<string, mixed>>  $people
     * @return array{team_a: list<string>, team_b: list<string>, players_a: list<array<string, mixed>>, players_b: list<array<string, mixed>>}
     */
    private function teams(OpenPlayMatch $match, Collection $people): array
    {
        $side = fn (?array $ids): array => array_map(
            fn ($id): array => $people->get((int) $id) ?? PublicPlayer::card(null),
            array_values($ids ?? []),
        );
        $sideA = $side($match->team_a);
        $sideB = $side($match->team_b);

        return [
            'team_a' => array_column($sideA, 'name'),
            'team_b' => array_column($sideB, 'name'),
            'players_a' => $sideA,
            'players_b' => $sideB,
        ];
    }
}
