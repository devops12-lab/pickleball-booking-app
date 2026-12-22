<?php

namespace App\Services\OpenPlay;

use App\Enums\CompetitionStage;
use App\Enums\MatchLifecycleStatus;
use App\Enums\ParticipantState;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlayQualificationSnapshot;
use App\Models\OpenPlaySession;
use App\Support\Compat\QueueView;
use App\Support\OpenPlay\RetriesTransactions;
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
    ) {}

    /**
     * Build a live qualifying-stage status summary for the session.
     *
     * @return array<string, mixed>
     */
    public function qualifyingStatus(OpenPlaySession $session): array
    {
        $playoffConfig = is_array($session->playoff_config) ? $session->playoff_config : [];
        $playoffsEnabled = (bool) ($playoffConfig['enabled'] ?? false);
        $targetGames = $session->max_qualifying_games ?? $session->min_qualifying_games;

        $activeParticipants = $session->participants()
            ->whereNotIn('participant_state', [
                ParticipantState::Withdrawn->value,
                ParticipantState::CheckedOut->value,
            ])
            ->where('status', '!=', 'cancelled')
            ->get();

        $qualifyMode = $this->resolveQualifyMode($playoffConfig);
        $qualifyCount = $this->resolveQualifyCount($session, $playoffConfig, $activeParticipants->count());

        $qualifyingMatches = $session->matches()
            ->where(function ($q): void {
                $q->where('stage', 'qualifying')->orWhereNull('stage');
            })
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

        $isQualifyingComplete = $targetGames !== null
            && $activeParticipants->isNotEmpty()
            && $activeCount === 0
            && $playersAtTarget >= $activeParticipants->count();

        $latestSnapshot = $session->qualificationSnapshots()->latest('id')->first();

        return [
            'competition_stage' => $session->competitionStage()->value,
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
     * Compute full qualifying standings with configurable tiebreakers.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function standings(OpenPlaySession $session): Collection
    {
        $session->loadMissing('participants.user.playerProfile');

        $playoffConfig = is_array($session->playoff_config) ? $session->playoff_config : [];
        $tiebreakers = $this->resolveTiebreakers($playoffConfig);

        $tallies = $this->tallyQualifyingMatches($session);

        $rows = $session->participants
            ->filter(fn (OpenPlayParticipant $p): bool => $p->status !== 'cancelled' && $p->participant_state !== ParticipantState::Withdrawn)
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
                $games = max((int) $participant->games_played, $wins + $losses);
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

        $qualifyCount = $this->resolveQualifyCount($session, $playoffConfig, $sorted->count());

        return $sorted->map(function (array $row, int $index) use ($qualifyCount): array {
            $rank = $index + 1;
            $row['rank'] = $rank;
            $row['qualified'] = $rank <= $qualifyCount;

            return $row;
        });
    }

    /**
     * Freeze qualifying standings into an immutable snapshot and transition to PlayoffPending.
     */
    public function freezeStandings(
        OpenPlaySession $session,
        ?int $actorId = null,
        ?int $overrideQualifyCount = null,
        bool $force = false,
    ): OpenPlayQualificationSnapshot {
        return $this->transaction(function () use ($session, $actorId, $overrideQualifyCount, $force): OpenPlayQualificationSnapshot {
            $locked = OpenPlaySession::query()->lockForUpdate()->findOrFail($session->id);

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
                ->count();

            if ($activeQualifying > 0 && ! $force) {
                throw new RuntimeException(
                    "Cannot freeze qualifying standings while {$activeQualifying} qualifying match(es) are still active."
                );
            }

            // Dismiss any pending Semi-Auto proposals so reserved players are released.
            $proposals = $locked->matches()
                ->where('status', MatchLifecycleStatus::Proposed->value)
                ->get();

            foreach ($proposals as $proposal) {
                $this->matchmakingEngine->dismissProposal($proposal);
            }

            $playoffConfig = is_array($locked->playoff_config) ? $locked->playoff_config : [];
            $tiebreakers = $this->resolveTiebreakers($playoffConfig);
            $pairingStrategy = (string) ($playoffConfig['pairing_strategy'] ?? 'balanced_seed');

            $standings = $this->standings($locked);

            if ($standings->count() < 2) {
                throw new RuntimeException('At least 2 eligible participants are required to freeze standings.');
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
                'frozen_by' => $actorId,
                'tiebreaker_policy' => $tiebreakers,
                'standings_snapshot' => $standingsArray,
                'qualified_ids' => $qualifiedIds,
                'qualify_count' => $qualifyCount,
                'pairing_strategy' => $pairingStrategy,
                'frozen_at' => now(),
            ]);

            if (in_array($locked->competitionStage(), [CompetitionStage::Qualifying, CompetitionStage::QualifyingPaused], true)) {
                $locked->competition_stage = CompetitionStage::PlayoffPending->value;
                $locked->save();
            }

            $this->automationLogger->record(
                $locked,
                'standings_frozen',
                $actorId,
                [
                    'snapshot_id' => $snapshot->id,
                    'qualify_count' => $qualifyCount,
                    'qualified_ids' => $qualifiedIds,
                    'tiebreakers' => $tiebreakers,
                ],
            );

            return $snapshot;
        });
    }

    /**
     * Tally wins, losses, points_for, and points_against across completed qualifying matches.
     *
     * @return array<int, array{wins: int, losses: int, points_for: int, points_against: int}>
     */
    private function tallyQualifyingMatches(OpenPlaySession $session): array
    {
        $tallies = [];

        $matches = $session->matches()
            ->where(function ($q): void {
                $q->where('stage', 'qualifying')->orWhereNull('stage');
            })
            ->where('status', MatchLifecycleStatus::Completed->value)
            ->get(['team_a', 'team_b', 'score', 'winner_side']);

        foreach ($matches as $match) {
            $teamA = array_map('intval', $match->team_a ?? []);
            $teamB = array_map('intval', $match->team_b ?? []);

            $aPoints = 0;
            $bPoints = 0;
            if (! empty($match->score)) {
                preg_match_all('/(\d+)\s*[-:]\s*(\d+)/', (string) $match->score, $games, PREG_SET_ORDER);
                foreach ($games as $game) {
                    $aPoints += (int) $game[1];
                    $bPoints += (int) $game[2];
                }
            }

            $winnerSide = $match->winner_side;

            foreach ($teamA as $id) {
                $tallies[$id] ??= ['wins' => 0, 'losses' => 0, 'points_for' => 0, 'points_against' => 0];
                $tallies[$id]['points_for'] += $aPoints;
                $tallies[$id]['points_against'] += $bPoints;
                if ($winnerSide === 0) {
                    $tallies[$id]['wins']++;
                } elseif ($winnerSide === 1) {
                    $tallies[$id]['losses']++;
                }
            }

            foreach ($teamB as $id) {
                $tallies[$id] ??= ['wins' => 0, 'losses' => 0, 'points_for' => 0, 'points_against' => 0];
                $tallies[$id]['points_for'] += $bPoints;
                $tallies[$id]['points_against'] += $aPoints;
                if ($winnerSide === 1) {
                    $tallies[$id]['wins']++;
                } elseif ($winnerSide === 0) {
                    $tallies[$id]['losses']++;
                }
            }
        }

        return $tallies;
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
    private function resolveTiebreakers(array $playoffConfig): array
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
