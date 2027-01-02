<?php

namespace App\Services\OpenPlay;

use App\Enums\CompetitionStage;
use App\Enums\MatchLifecycleStatus;
use App\Enums\ParticipantState;
use App\Models\OpenPlayGroup;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlayQualificationSnapshot;
use App\Models\OpenPlaySession;
use App\Support\Compat\QueueView;
use App\Support\OpenPlay\GroupPlayoffs;
use App\Support\OpenPlay\RetriesTransactions;
use App\Support\OpenPlay\StandingsTally;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use RuntimeException;

/**
 * Tracks qualifying-stage progress, calculates tiebreaker-aware standings,
 * and freezes immutable qualification snapshots prior to playoff generation.
 */
class QualificationService
{
    use RetriesTransactions;

    /**
     * @var list<string>
     */
    public const DEFAULT_TIEBREAKERS = [
        'wins',
        'win_pct',
        'point_diff',
        'points_for',
    ];

    public function __construct(
        private readonly AutomationLogger $automationLogger,
        private readonly MatchmakingEngine $matchmakingEngine,
        private readonly GroupStandings $groupStandings,
    ) {}

    /**
     * Build a live qualifying-stage status summary for the session, or for one skill group.
     *
     * @return array<string, mixed>
     */
    public function qualifyingStatus(OpenPlaySession $session, ?OpenPlayGroup $group = null): array
    {
        $playoffConfig = GroupPlayoffs::config($session, $group);
        $playoffsEnabled = (bool) ($playoffConfig['enabled'] ?? false)
            && ($group !== null || GroupPlayoffs::canRunSessionWide($session));
        $targetGames = $group?->games_per_player ?? $session->max_qualifying_games ?? $session->min_qualifying_games;

        $activeParticipants = $this->arrived($session, $group);

        $qualifyMode = $this->resolveQualifyMode($playoffConfig);
        $qualifyCount = $this->resolveQualifyCount($session, $playoffConfig, $activeParticipants->count());

        $qualifyingMatches = $session->matches()
            ->where(function ($q): void {
                $q->where('stage', 'qualifying')->orWhereNull('stage');
            })
            ->when($group !== null, fn ($query) => $query->where('open_play_group_id', $group->id))
            ->get();

        $completedCount = $qualifyingMatches->filter(
            fn (OpenPlayMatch $m): bool => $m->status === MatchLifecycleStatus::Completed
        )->count();

        $proposedCount = $qualifyingMatches->filter(
            fn (OpenPlayMatch $m): bool => $m->status === MatchLifecycleStatus::Proposed
        )->count();

        $activeCount = $qualifyingMatches->filter(
            fn (OpenPlayMatch $m): bool => ! $m->status->isTerminal() && $m->status !== MatchLifecycleStatus::Proposed
        )->count();

        $playersAtTarget = $targetGames !== null
            ? $activeParticipants->filter(fn (OpenPlayParticipant $p): bool => (int) $p->games_played >= $targetGames)->count()
            : 0;

        $isScheduleDone = $group !== null && $activeCount === 0 && $completedCount > 0
            && app(RoundSchedules::class)->isPlayedOut($session, $group);

        $isQualifyingComplete = $isScheduleDone || ($targetGames !== null
            && $activeParticipants->isNotEmpty()
            && $activeCount === 0
            && $playersAtTarget >= $activeParticipants->count());

        $latestSnapshot = $this->latestSnapshot($session, $group);

        return [
            'competition_stage' => ($group ?? $session)->competitionStage()->value,
            'playoffs_enabled' => $playoffsEnabled,
            'qualify_mode' => $qualifyMode,
            'qualify_count' => $qualifyCount,
            'target_games_per_player' => $targetGames,
            'active_participants_count' => $activeParticipants->count(),
            'completed_qualifying_matches' => $completedCount,
            'active_qualifying_matches' => $activeCount,
            'proposed_matches' => $proposedCount,
            'players_at_target' => $playersAtTarget,
            'is_qualifying_complete' => $isQualifyingComplete,
            'can_freeze' => $activeCount === 0 && $activeParticipants->count() >= 2,
            'has_frozen_snapshot' => $latestSnapshot !== null,
            'latest_snapshot' => $latestSnapshot === null ? null : [
                'id' => (string) $latestSnapshot->id,
                'qualify_count' => (int) $latestSnapshot->qualify_count,
                'pairing_strategy' => $latestSnapshot->pairing_strategy,
                'tiebreaker_policy' => $latestSnapshot->tiebreaker_policy,
                'qualified_ids' => $latestSnapshot->qualified_ids,
                'frozen_at' => $latestSnapshot->frozen_at?->toISOString(),
            ],
        ];
    }

    /**
     * Who counts toward finishing the games. Once play starts, someone who never came
     * doesn't hold up the playoffs.
     *
     * @return Collection<int, OpenPlayParticipant>
     */
    public function arrived(OpenPlaySession $session, ?OpenPlayGroup $group = null): Collection
    {
        return $session->participants()
            ->whereNotIn('participant_state', [
                ParticipantState::Withdrawn->value,
                ParticipantState::CheckedOut->value,
            ])
            ->whereNotIn('status', OpenPlayParticipant::NOT_IN)
            ->when($group !== null, fn ($query) => $query->where('open_play_group_id', $group->id))
            ->get()
            ->reject(fn (OpenPlayParticipant $p): bool => self::neverCame($session, $p))
            ->values();
    }

    private static function neverCame(OpenPlaySession $session, OpenPlayParticipant $participant): bool
    {
        return $session->status->isActive()
            && (int) $participant->games_played === 0
            && in_array($participant->participant_state, [ParticipantState::Registered, ParticipantState::Waitlisted], true);
    }

    public function latestSnapshot(OpenPlaySession $session, ?OpenPlayGroup $group = null): ?OpenPlayQualificationSnapshot
    {
        return $session->qualificationSnapshots()->where('open_play_group_id', $group?->id)->latest('id')->first();
    }

    /**
     * A group's players who can go to its playoffs, best first. Fixed partners rank
     * as a team, so both come one after the other.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function groupRows(OpenPlaySession $session, OpenPlayGroup $group): Collection
    {
        $session->loadMissing('participants.user.playerProfile');
        $people = $session->participants->keyBy('id');
        $rows = GroupPlayoffs::hasFixedTeams($session)
            ? $this->groupStandings->teams($session, $group)
            : $this->groupStandings->players($session, $group);

        return collect($rows)
            ->filter(fn (array $row): bool => $row['can_qualify'])
            ->flatMap(fn (array $row): array => array_map(fn (int $id): array => [
                'participant_id' => $id,
                'user_id' => (int) $people->get($id)?->user_id,
                'player' => QueueView::player($people->get($id)),
                'skill_rating' => (float) ($people->get($id)?->skill_rating ?? 3.0),
                ...Arr::only($row, ['games', 'wins', 'losses', 'win_pct', 'points_for', 'points_against', 'point_diff']),
            ], $row['ids']))
            ->values()
            ->map(fn (array $row, int $index): array => [...$row, 'rank' => $index + 1, 'qualified' => false]);
    }

    /**
     * Compute full qualifying standings with configurable tiebreakers.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function standings(OpenPlaySession $session, ?OpenPlayGroup $group = null): Collection
    {
        if ($group !== null) {
            $rows = $this->groupRows($session, $group);
            $count = $this->resolveQualifyCount($session, GroupPlayoffs::config($session, $group), $rows->count());

            return $rows->map(fn (array $row): array => [...$row, 'qualified' => $row['rank'] <= $count]);
        }

        $session->loadMissing('participants.user.playerProfile');

        $playoffConfig = is_array($session->playoff_config) ? $session->playoff_config : [];
        $tiebreakers = self::resolveTiebreakers($playoffConfig);

        $tallies = StandingsTally::qualifying($session);

        $rows = $session->participants
            ->filter(fn (OpenPlayParticipant $p): bool => ! in_array($p->status, OpenPlayParticipant::NOT_IN, true) && $p->participant_state !== ParticipantState::Withdrawn)
            // Once play starts, someone who hasn't arrived or is on the waitlist can't qualify.
            ->reject(fn (OpenPlayParticipant $p): bool => self::neverCame($session, $p))
            ->map(function (OpenPlayParticipant $participant) use ($tallies): array {
                $id = (int) $participant->id;
                $stats = $tallies[$id] ?? [
                    'wins' => 0,
                    'losses' => 0,
                    'points_for' => 0,
                    'points_against' => 0,
                ];

                $wins = $stats['wins'];
                $losses = $stats['losses'];
                $games = $wins + $losses > 0 ? $wins + $losses : (int) $participant->games_played;
                $pointsFor = $stats['points_for'];
                $pointsAgainst = $stats['points_against'];
                $pointDiff = $pointsFor - $pointsAgainst;

                return [
                    'participant_id' => $id,
                    'user_id' => (int) $participant->user_id,
                    'player' => QueueView::player($participant),
                    'skill_rating' => (float) ($participant->skill_rating ?? 3.0),
                    'games' => $games,
                    'wins' => $wins,
                    'losses' => $losses,
                    'win_pct' => $games > 0 ? round(($wins / $games) * 100, 1) : 0.0,
                    'points_for' => $pointsFor,
                    'points_against' => $pointsAgainst,
                    'point_diff' => $pointDiff,
                    'rank' => 0,
                    'qualified' => false,
                ];
            })
            ->values();

        $sorted = $rows->sort(function (array $a, array $b) use ($tiebreakers): int {
            foreach ($tiebreakers as $criterion) {
                $left = $a[$criterion] ?? 0;
                $right = $b[$criterion] ?? 0;

                if ($left === $right) {
                    continue;
                }

                return $right <=> $left;
            }

            return $a['participant_id'] <=> $b['participant_id'];
        })->values();

        if (GroupPlayoffs::hasFixedTeams($session)) {
            $sorted = $this->partnersTogether($session, $sorted);
        }

        $qualifyCount = $this->resolveQualifyCount($session, $playoffConfig, $sorted->count());

        return $sorted->map(function (array $row, int $index) use ($qualifyCount): array {
            $rank = $index + 1;
            $row['rank'] = $rank;
            $row['qualified'] = $rank <= $qualifyCount;

            return $row;
        });
    }

    /**
     * Partners take neighbouring places, where the better one ranks, so the cut for the
     * playoffs never falls between them. Players without a partner come last.
     *
     * @param  Collection<int, array<string, mixed>>  $rows  Best first.
     * @return Collection<int, array<string, mixed>>
     */
    private function partnersTogether(OpenPlaySession $session, Collection $rows): Collection
    {
        $byId = $rows->keyBy('participant_id');
        $place = $byId->keys()->flip();
        $pairs = collect(FixedPairs::among($session, $byId->keys()))
            ->map(fn (array $pair): array => $place[$pair[0]] < $place[$pair[1]] ? $pair : array_reverse($pair))
            ->sortBy(fn (array $pair): int => $place[$pair[0]]);
        $paired = $pairs->flatten()->all();

        return collect([...$paired, ...$byId->keys()->diff($paired)])->map(fn (int $id): array => $byId[$id])->values();
    }

    /**
     * Freeze qualifying standings into an immutable snapshot and transition to PlayoffPending.
     */
    public function freezeStandings(
        OpenPlaySession $session,
        ?int $actorId = null,
        ?int $overrideQualifyCount = null,
        bool $force = false,
        ?OpenPlayGroup $group = null,
    ): OpenPlayQualificationSnapshot {
        return $this->transaction(function () use ($session, $actorId, $overrideQualifyCount, $force, $group): OpenPlayQualificationSnapshot {
            $locked = OpenPlaySession::query()->lockForUpdate()->findOrFail($session->id);
            $group = $group === null ? null : OpenPlayGroup::query()->with('courts')->lockForUpdate()->findOrFail($group->id);
            $this->checkScope($locked, $group);
            $members = $group === null ? [] : $group->participants()->pluck('id')->map(fn ($id): int => (int) $id)->all();

            $activeQualifying = $locked->matches()
                ->where(function ($q): void {
                    $q->where('stage', 'qualifying')->orWhereNull('stage');
                })
                ->whereNotIn('status', [
                    MatchLifecycleStatus::Completed->value,
                    MatchLifecycleStatus::Cancelled->value,
                    MatchLifecycleStatus::Voided->value,
                    MatchLifecycleStatus::Proposed->value,
                ])
                ->get()
                // A mixed match still holds players this group needs.
                ->filter(fn (OpenPlayMatch $match): bool => $group === null
                    || (int) $match->open_play_group_id === (int) $group->id
                    || array_intersect($match->allPlayerIds(), $members) !== [])
                ->count();

            if ($activeQualifying > 0 && ! $force) {
                throw new RuntimeException(
                    "Finish the qualifying matches still being played ({$activeQualifying}) before you lock the standings."
                );
            }

            // Dismiss any pending Semi-Auto proposals so reserved players are released.
            $proposals = $locked->matches()
                ->where('status', MatchLifecycleStatus::Proposed->value)
                ->when($group !== null, fn ($query) => $query->where('open_play_group_id', $group->id))
                ->get();

            foreach ($proposals as $proposal) {
                $this->matchmakingEngine->dismissProposal($proposal);
            }

            $playoffConfig = GroupPlayoffs::config($locked, $group);
            $tiebreakers = $group === null ? self::resolveTiebreakers($playoffConfig) : GroupPlayoffs::tiebreakers($group);
            $pairingStrategy = (string) ($playoffConfig['pairing_strategy'] ?? 'balanced_seed');

            $standings = $this->standings($locked, $group);

            if ($standings->count() < 2) {
                throw new RuntimeException('You need at least 2 players with enough games before you can lock the standings.');
            }

            $requestedQualify = $overrideQualifyCount ?? $this->resolveQualifyCount($locked, $playoffConfig, $standings->count());
            $qualifyCount = min($standings->count(), max(2, $requestedQualify));

            if (($locked->play_mode ?? 'doubles') === 'doubles' && $qualifyCount % 2 !== 0) {
                $qualifyCount = max(2, $qualifyCount - 1);
            }

            $standingsArray = $standings->map(function (array $row) use ($qualifyCount): array {
                $row['qualified'] = $row['rank'] <= $qualifyCount;

                return $row;
            })->values()->all();

            $qualifiedIds = collect($standingsArray)
                ->filter(fn (array $r): bool => $r['qualified'])
                ->pluck('participant_id')
                ->map(fn ($id): int => (int) $id)
                ->values()
                ->all();

            $snapshot = OpenPlayQualificationSnapshot::query()->create([
                'open_play_session_id' => $locked->id,
                'open_play_group_id' => $group?->id,
                'frozen_by' => $actorId,
                'tiebreaker_policy' => $tiebreakers,
                'standings_snapshot' => $standingsArray,
                'qualified_ids' => $qualifiedIds,
                'qualify_count' => $qualifyCount,
                'pairing_strategy' => $pairingStrategy,
                'frozen_at' => now(),
            ]);

            $scope = $group ?? $locked;

            if (in_array($scope->competitionStage(), [CompetitionStage::Qualifying, CompetitionStage::QualifyingPaused], true)) {
                $scope->competition_stage = CompetitionStage::PlayoffPending->value;
                $scope->save();
            }

            $this->automationLogger->record(
                $locked,
                'standings_frozen',
                $actorId,
                [
                    'snapshot_id' => $snapshot->id,
                    'group' => $group?->name,
                    'qualify_count' => $qualifyCount,
                    'qualified_ids' => $qualifiedIds,
                    'tiebreakers' => $tiebreakers,
                ],
            );

            return $snapshot;
        });
    }

    /** @throws RuntimeException When this bracket would compare groups the host keeps apart, or isn't set up. */
    public function checkScope(OpenPlaySession $session, ?OpenPlayGroup $group): void
    {
        if ($group === null) {
            if (! GroupPlayoffs::canRunSessionWide($session)) {
                throw new RuntimeException('This session has skill groups, so each group has its own playoffs. Choose a group first.');
            }

            return;
        }

        $config = GroupPlayoffs::config($session, $group);

        if (empty($config['enabled'])) {
            throw new RuntimeException("Turn on playoffs for {$group->name} in the group settings first.");
        }

        if (isset(($problems = GroupPlayoffs::problems($session, $config, null))['pairing_strategy'])) {
            throw new RuntimeException($problems['pairing_strategy'].' You can set it in the group settings.');
        }
    }

    /**
     * @param  array<string, mixed>  $playoffConfig
     */
    private function resolveQualifyMode(array $playoffConfig): string
    {
        if (($playoffConfig['qualify_mode'] ?? null) === 'all_checked_in') {
            return 'all_checked_in';
        }

        if (! isset($playoffConfig['qualify_count']) || (int) $playoffConfig['qualify_count'] <= 0) {
            return 'all_checked_in';
        }

        return 'top_n';
    }

    /**
     * @param  array<string, mixed>  $playoffConfig
     */
    private function resolveQualifyCount(OpenPlaySession $session, array $playoffConfig, int $eligibleCount): int
    {
        $mode = $this->resolveQualifyMode($playoffConfig);
        $raw = $mode === 'all_checked_in'
            ? max(2, $eligibleCount)
            : max(2, (int) ($playoffConfig['qualify_count'] ?? $eligibleCount));

        if ($eligibleCount >= 2) {
            $raw = min($eligibleCount, $raw);
        }

        if (($session->play_mode ?? 'doubles') === 'doubles' && $raw % 2 !== 0) {
            $raw = max(2, $raw - 1);
        }

        return $raw;
    }

    /**
     * @param  array<string, mixed>  $playoffConfig
     * @return list<string>
     */
    public static function resolveTiebreakers(array $playoffConfig): array
    {
        $allowed = ['wins', 'win_pct', 'point_diff', 'points_for'];
        $configured = $playoffConfig['tiebreakers'] ?? self::DEFAULT_TIEBREAKERS;

        if (! is_array($configured) || $configured === []) {
            return self::DEFAULT_TIEBREAKERS;
        }

        $filtered = array_values(array_filter(
            $configured,
            fn ($key): bool => is_string($key) && in_array($key, $allowed, true),
        ));

        return $filtered !== [] ? $filtered : self::DEFAULT_TIEBREAKERS;
    }
}
