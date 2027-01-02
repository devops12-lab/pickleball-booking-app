<?php

namespace App\Services\OpenPlay;

use App\Enums\CompetitionStage;
use App\Models\OpenPlayGroup;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Models\OpenPlayTeam;
use App\Models\OpenPlayTeamMember;
use App\Support\OpenPlay\GroupPlayoffs;
use App\Support\OpenPlay\RetriesTransactions;
use Illuminate\Support\Collection;
use RuntimeException;

/**
 * Generates seeded playoff teams from a frozen qualification snapshot.
 *
 * Supports:
 *  - balanced_seed:  (Rank 1 + Rank N), (Rank 2 + Rank N-1), ...
 *  - ranked:         (Rank 1 + Rank 2), (Rank 3 + Rank 4), ...
 *  - random:         Auditable seeded shuffle of qualified participants
 *  - skill_balanced: Pairs highest skill rating with lowest skill rating
 *  - fixed_partners: Preserves existing pre-registered partnerships
 *  - singles:        Wraps each qualified player in a 1-member seeded team
 */
class PlayoffTeamGenerator
{
    use RetriesTransactions;

    /**
     * @var list<string>
     */
    public const PAIRING_STRATEGIES = [
        'balanced_seed',
        'ranked',
        'random',
        'skill_balanced',
    ];

    public function __construct(
        private readonly QualificationService $qualificationService,
        private readonly AutomationLogger $automationLogger,
    ) {}

    /**
     * Generate (or regenerate before playoffs start) seeded playoff teams.
     *
     * @return Collection<int, OpenPlayTeam>
     */
    public function generateTeams(
        OpenPlaySession $session,
        ?string $pairingStrategy = null,
        ?int $actorId = null,
        ?int $overrideQualifyCount = null,
        ?OpenPlayGroup $group = null,
    ): Collection {
        return $this->transaction(function () use ($session, $pairingStrategy, $actorId, $overrideQualifyCount, $group): Collection {
            $locked = OpenPlaySession::query()->lockForUpdate()->findOrFail($session->id);
            $group = $group?->fresh();

            if (($group ?? $locked)->competitionStage() === CompetitionStage::Playoffs) {
                throw new RuntimeException("The playoffs have already started, so the teams can't change.");
            }

            $snapshot = $this->qualificationService->latestSnapshot($locked, $group);
            if ($snapshot === null || ($overrideQualifyCount !== null && (int) $snapshot->qualify_count !== $overrideQualifyCount)) {
                $snapshot = $this->qualificationService->freezeStandings($locked, $actorId, $overrideQualifyCount, group: $group);
            }

            $playoffConfig = GroupPlayoffs::config($locked, $group);
            $strategy = $pairingStrategy ?? (string) ($playoffConfig['pairing_strategy'] ?? $snapshot->pairing_strategy ?? 'balanced_seed');
            if (! in_array($strategy, self::PAIRING_STRATEGIES, true)) {
                $strategy = 'balanced_seed';
            }

            $qualifiedRows = collect($snapshot->standings_snapshot ?? [])
                ->filter(fn (array $row): bool => (bool) ($row['qualified'] ?? false))
                ->sortBy('rank')
                ->values();

            if ($qualifiedRows->count() < 2) {
                throw new RuntimeException('You need at least 2 qualified players to make playoff teams.');
            }

            $playMode = $locked->play_mode ?? 'doubles';
            $randomSeed = null;

            if ($playMode === 'singles') {
                $pairs = $qualifiedRows->map(fn (array $row): array => [$row])->values()->all();
            } elseif ($group !== null && GroupPlayoffs::hasFixedTeams($locked)) {
                $pairs = $this->fixedPairs($locked, $qualifiedRows);
            } elseif ($group === null && $this->shouldUseFixedPartners($locked)) {
                $pairs = $this->pairFixedPartners($locked, $qualifiedRows);
            } else {
                if ($qualifiedRows->count() % 2 !== 0) {
                    $qualifiedRows = $qualifiedRows->slice(0, $qualifiedRows->count() - 1)->values();
                }

                if ($qualifiedRows->count() < 4) {
                    throw new RuntimeException('You need at least 4 qualified players for doubles playoffs.');
                }

                [$pairs, $randomSeed] = $this->pairIndividuals($qualifiedRows, $strategy);
            }

            $created = $this->replaceTeams($locked, $group, $pairs);

            $this->automationLogger->record(
                $locked,
                'playoff_teams_generated',
                $actorId,
                [
                    'snapshot_id' => $snapshot->id,
                    'group' => $group?->name,
                    'pairing_strategy' => $strategy,
                    'random_seed' => $randomSeed,
                    'team_count' => $created->count(),
                ],
            );

            return $created;
        });
    }

    /**
     * The host's own teams from the players who got through. The bracket still puts the
     * team with the best player first.
     *
     * @param  list<list<int>>  $teams  Two participant ids each.
     * @return Collection<int, OpenPlayTeam>
     *
     * @throws RuntimeException When the teams are final, or don't use every player once.
     */
    public function chooseTeams(OpenPlaySession $session, array $teams, ?int $actorId = null, ?OpenPlayGroup $group = null): Collection
    {
        return $this->transaction(function () use ($session, $teams, $actorId, $group): Collection {
            $locked = OpenPlaySession::query()->lockForUpdate()->findOrFail($session->id);
            $group = $group?->fresh();
            $this->qualificationService->checkScope($locked, $group);

            if (in_array(($group ?? $locked)->competitionStage(), [CompetitionStage::Playoffs, CompetitionStage::Completed], true)) {
                throw new RuntimeException("The playoffs have already started, so the teams can't change.");
            }

            if (GroupPlayoffs::isSingles($locked) || GroupPlayoffs::hasFixedTeams($locked)) {
                throw new RuntimeException(GroupPlayoffs::isSingles($locked)
                    ? 'Singles has no teams to choose.'
                    : 'Fixed partners stay together in the playoffs.');
            }

            $snapshot = $this->qualificationService->latestSnapshot($locked, $group)
                ?? $this->qualificationService->freezeStandings($locked, $actorId, group: $group);
            $qualified = collect($snapshot->standings_snapshot ?? [])
                ->filter(fn (array $row): bool => (bool) ($row['qualified'] ?? false))
                ->keyBy(fn (array $row): int => (int) $row['participant_id']);
            $chosen = array_merge(...$teams);

            if (count($chosen) !== count(array_unique($chosen)) || $qualified->keys()->diff($chosen)->isNotEmpty() || collect($chosen)->diff($qualified->keys())->isNotEmpty()) {
                throw new RuntimeException('Put every player who got through on one team. Refresh to see the latest list.');
            }

            $pairs = collect($teams)
                ->map(fn (array $ids): array => array_map(fn (int $id): array => $qualified[$id], $ids))
                ->sortBy(fn (array $pair): int => min($pair[0]['rank'], $pair[1]['rank']))
                ->values()
                ->all();
            $created = $this->replaceTeams($locked, $group, $pairs);
            $this->automationLogger->record($locked, 'playoff_teams_chosen', $actorId, ['group' => $group?->name, 'teams' => $teams]);

            return $created;
        });
    }

    /**
     * Save the draft teams, best seed first, in place of the ones before.
     *
     * @param  list<list<array<string, mixed>>>  $pairs
     * @return Collection<int, OpenPlayTeam>
     */
    private function replaceTeams(OpenPlaySession $locked, ?OpenPlayGroup $group, array $pairs): Collection
    {
        // Clear the draft playoff teams made before, but never another group's.
        OpenPlayTeam::query()
            ->where('open_play_session_id', $locked->id)
            ->where('open_play_group_id', $group?->id)
            ->where('is_playoff_team', true)
            ->delete();

        $created = collect();
        $participantMap = OpenPlayParticipant::query()
            ->where('open_play_session_id', $locked->id)
            ->with('user')
            ->get()
            ->keyBy('id');

        foreach ($pairs as $index => $members) {
            $seed = $index + 1;
            $names = $this->teamName($locked, $group, $seed, array_map(
                fn (array $row): string => (string) ($participantMap->get((int) $row['participant_id'])?->user?->name ?? ($row['player']['name'] ?? 'Player')),
                $members,
            ));

            $team = OpenPlayTeam::query()->create([
                'open_play_session_id' => $locked->id,
                'open_play_group_id' => $group?->id,
                'name' => $names,
                'seed' => $seed,
                'is_playoff_team' => true,
                'status' => 'active',
                'version' => 1,
            ]);

            foreach ($members as $memberRow) {
                $pid = (int) $memberRow['participant_id'];
                OpenPlayTeamMember::query()->create([
                    'open_play_team_id' => $team->id,
                    'open_play_participant_id' => $pid,
                ]);
            }

            $created->push($team->load('members.participant.user'));
        }

        return $created;
    }

    /**
     * Two players trade places in the draft teams. Seeds stay where they are.
     *
     * @throws RuntimeException When the teams are final or can't be split.
     */
    public function swap(OpenPlaySession $session, int $one, int $two, ?int $actorId = null, ?OpenPlayGroup $group = null): void
    {
        $this->transaction(function () use ($session, $one, $two, $actorId, $group): void {
            $locked = OpenPlaySession::query()->lockForUpdate()->findOrFail($session->id);
            $group = $group?->fresh();

            if (in_array(($group ?? $locked)->competitionStage(), [CompetitionStage::Playoffs, CompetitionStage::Completed], true)) {
                throw new RuntimeException("The playoffs have already started, so the teams can't change.");
            }

            if (GroupPlayoffs::hasFixedTeams($locked)) {
                throw new RuntimeException('Fixed partners stay together in the playoffs.');
            }

            $seats = OpenPlayTeamMember::query()
                ->whereIn('open_play_participant_id', [$one, $two])
                ->whereHas('team', fn ($query) => $query
                    ->where('open_play_session_id', $locked->id)
                    ->where('open_play_group_id', $group?->id)
                    ->where('is_playoff_team', true))
                ->get();

            if ($seats->count() !== 2 || $seats->pluck('open_play_team_id')->unique()->count() !== 2) {
                throw new RuntimeException('Choose two players from different teams.');
            }

            [$first, $second] = [$seats[0], $seats[1]];
            $firstPlayer = $first->open_play_participant_id;
            $first->update(['open_play_participant_id' => $second->open_play_participant_id]);
            $second->update(['open_play_participant_id' => $firstPlayer]);

            $teams = OpenPlayTeam::query()->with('members.participant.user')->findMany($seats->pluck('open_play_team_id'));
            // Names are unique, so both old ones go before the new ones are made.
            $teams->each(fn (OpenPlayTeam $team) => $team->update(['name' => "Changing {$team->id}"]));
            $teams->each(fn (OpenPlayTeam $team) => $team->update(['name' => $this->teamName(
                $locked,
                $group,
                (int) $team->seed,
                $team->members->map(fn (OpenPlayTeamMember $member): string => (string) ($member->participant?->user?->name ?? $member->participant?->guest_name ?? 'Player'))->all(),
            )]));

            $this->automationLogger->record($locked, 'playoff_players_swapped', $actorId, ['group' => $group?->name, 'participant_ids' => [$one, $two]]);
        });
    }

    /**
     * First names, plus the seed when another team has the same ones: names are unique.
     *
     * @param  list<string>  $players
     */
    private function teamName(OpenPlaySession $session, ?OpenPlayGroup $group, int $seed, array $players): string
    {
        $names = collect($players)
            ->map(function (string $player): string {
                $fullName = trim($player);
                $parts = preg_split('/\s+/', $fullName) ?: [];

                foreach ($parts as $part) {
                    if (! in_array(strtolower($part), ['mr.', 'mrs.', 'ms.', 'miss', 'dr.', 'prof.'], true)) {
                        return $part;
                    }
                }

                return $fullName ?: 'Player';
            })
            ->implode(' / ');
        $names = $names === '' ? "Seed #{$seed}" : $names;

        // Two pairs can share the same first names, and team names are unique.
        $isTaken = fn (string $name): bool => OpenPlayTeam::query()
            ->where('open_play_session_id', $session->id)
            ->where('name', $name)
            ->exists();

        foreach (["{$names} (seed {$seed})", "{$names} ({$group?->name}, seed {$seed})"] as $other) {
            $names = $isTaken($names) ? $other : $names;
        }

        return $names;
    }

    /**
     * Pair qualified individuals into doubles teams.
     *
     * @param  Collection<int, array<string, mixed>>  $qualifiedRows
     * @return array{0: list<list<array<string, mixed>>>, 1: int|null}
     */
    private function pairIndividuals(Collection $qualifiedRows, string $strategy): array
    {
        $rows = $qualifiedRows->values()->all();
        $count = count($rows);
        $pairs = [];
        $randomSeed = null;

        if ($strategy === 'ranked') {
            for ($i = 0; $i < $count; $i += 2) {
                $pairs[] = [$rows[$i], $rows[$i + 1]];
            }

            return [$pairs, null];
        }

        if ($strategy === 'random') {
            $randomSeed = random_int(100000, 999999);
            mt_srand($randomSeed);
            $shuffled = $rows;
            for ($i = count($shuffled) - 1; $i > 0; $i--) {
                $j = mt_rand(0, $i);
                [$shuffled[$i], $shuffled[$j]] = [$shuffled[$j], $shuffled[$i]];
            }
            for ($i = 0; $i < $count; $i += 2) {
                $pairs[] = [$shuffled[$i], $shuffled[$i + 1]];
            }

            return [$pairs, $randomSeed];
        }

        if ($strategy === 'skill_balanced') {
            usort($rows, function (array $a, array $b): int {
                $skillCmp = ((float) ($b['skill_rating'] ?? 3.0)) <=> ((float) ($a['skill_rating'] ?? 3.0));
                if ($skillCmp !== 0) {
                    return $skillCmp;
                }

                return ((int) $a['rank']) <=> ((int) $b['rank']);
            });

            $half = intdiv($count, 2);
            for ($i = 0; $i < $half; $i++) {
                $pairs[] = [$rows[$i], $rows[$count - 1 - $i]];
            }

            return [$pairs, null];
        }

        // Default: balanced_seed — (Rank 1 + Rank N), (Rank 2 + Rank N-1), ...
        // Seeded deterministically by highest-ranked member (Seed 1 contains Rank 1).
        $half = intdiv($count, 2);
        for ($i = 0; $i < $half; $i++) {
            $pairs[] = [$rows[$i], $rows[$count - 1 - $i]];
        }

        return [$pairs, null];
    }

    private function shouldUseFixedPartners(OpenPlaySession $session): bool
    {
        if (($session->format ?? '') === 'fixed_partners') {
            return true;
        }

        return OpenPlayTeam::query()
            ->where('open_play_session_id', $session->id)
            ->where('is_playoff_team', false)
            ->exists();
    }

    /**
     * Preserve existing fixed partnerships, ordered by best combined qualifying rank.
     *
     * @param  Collection<int, array<string, mixed>>  $qualifiedRows
     * @return list<list<array<string, mixed>>>
     */
    private function pairFixedPartners(OpenPlaySession $session, Collection $qualifiedRows): array
    {
        $pairs = $this->fixedPairs($session, $qualifiedRows);

        // The host makes the pairs. Players without a partner are left out, never paired here.
        if (count($pairs) >= 2 || FixedPairs::applies($session)) {
            return $pairs;
        }

        // Fall back to balanced_seed if fixed teams were incomplete.
        [$fallback] = $this->pairIndividuals($qualifiedRows, 'balanced_seed');

        return $fallback;
    }

    /**
     * The registered teams with both partners qualified, best ranked first.
     *
     * @param  Collection<int, array<string, mixed>>  $qualifiedRows
     * @return list<list<array<string, mixed>>>
     */
    private function fixedPairs(OpenPlaySession $session, Collection $qualifiedRows): array
    {
        $rowByParticipant = $qualifiedRows->keyBy('participant_id');
        $existingTeams = OpenPlayTeam::query()
            ->where('open_play_session_id', $session->id)
            ->where('is_playoff_team', false)
            ->with('members')
            ->get();

        $pairs = [];

        foreach ($existingTeams as $team) {
            $memberRows = [];
            foreach ($team->members as $member) {
                $pid = (int) $member->open_play_participant_id;
                if ($rowByParticipant->has($pid)) {
                    $memberRows[] = $rowByParticipant->get($pid);
                }
            }

            if (count($memberRows) === 2) {
                $pairs[] = $memberRows;
            }
        }

        // Sort fixed teams by their highest-ranked member.
        usort($pairs, fn (array $a, array $b): int => min($a[0]['rank'], $a[1]['rank']) <=> min($b[0]['rank'], $b[1]['rank']));

        return $pairs;
    }
}
