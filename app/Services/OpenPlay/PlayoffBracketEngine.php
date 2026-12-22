<?php

namespace App\Services\OpenPlay;

use App\Enums\CompetitionStage;
use App\Enums\MatchLifecycleStatus;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlaySession;
use App\Models\OpenPlayTeam;
use App\Support\OpenPlay\RetriesTransactions;
use Illuminate\Support\Collection;
use RuntimeException;

/**
 * Generates and advances Open Play playoff brackets:
 *  - single_elimination (with BYEs and optional third-place match)
 *  - championship_only (top 2 seeds direct final)
 *  - double_elimination (Upper + Lower + Grand Final + conditional Grand Final Reset)
 */
class PlayoffBracketEngine
{
    use RetriesTransactions;

    public function __construct(
        private readonly PlayoffTeamGenerator $teamGenerator,
        private readonly CourtAllocator $courtAllocator,
        private readonly AutomationLogger $automationLogger,
    ) {}

    /**
     * Generate the full playoff bracket for a session and assign free courts to ready matches.
     *
     * @return Collection<int, OpenPlayMatch>
     */
    public function generateBracket(
        OpenPlaySession $session,
        ?int $actorId = null,
        ?int $overrideQualifyCount = null,
        ?string $pairingStrategy = null,
    ): Collection {
        return $this->transaction(function () use ($session, $actorId, $overrideQualifyCount, $pairingStrategy): Collection {
            $locked = OpenPlaySession::query()->lockForUpdate()->findOrFail($session->id);

            $existingPlayoffMatches = $locked->matches()
                ->where('stage', 'playoff')
                ->whereNotIn('status', [MatchLifecycleStatus::Cancelled->value, MatchLifecycleStatus::Voided->value])
                ->exists();

            if ($existingPlayoffMatches) {
                throw new RuntimeException('A playoff bracket has already been generated for this session.');
            }

            $teams = OpenPlayTeam::query()
                ->where('open_play_session_id', $locked->id)
                ->where('is_playoff_team', true)
                ->with('members')
                ->orderBy('seed')
                ->get();

            if ($teams->isEmpty() || $overrideQualifyCount !== null) {
                $teams = $this->teamGenerator->generateTeams($locked, $pairingStrategy, $actorId, $overrideQualifyCount);
            }

            if ($teams->count() < 2) {
                throw new RuntimeException('At least 2 playoff teams are required to generate a bracket.');
            }

            $playoffConfig = is_array($locked->playoff_config) ? $locked->playoff_config : [];
            $format = (string) ($playoffConfig['format'] ?? 'single_elimination');
            $thirdPlace = (bool) ($playoffConfig['third_place_match'] ?? false);
            $grandFinalReset = (bool) ($playoffConfig['grand_final_reset'] ?? true);

            $baseMatchNumber = (int) ($locked->matches()->max('match_number') ?? 0);

            $matches = match ($format) {
                'championship_only' => $this->buildChampionshipOnly($locked, $teams->take(2)->values(), $baseMatchNumber),
                'double_elimination' => $this->buildDoubleElimination($locked, $teams, $baseMatchNumber, $grandFinalReset),
                default => $this->buildSingleElimination($locked, $teams, $baseMatchNumber, $thirdPlace),
            };

            $locked->competition_stage = CompetitionStage::Playoffs->value;
            $locked->save();

            // Resolve Round 1 BYEs immediately so recipients advance cleanly.
            $this->resolveByes($locked);

            // Auto-assign any free session courts to ready playoff matches.
            $this->assignAvailableCourts($locked);

            $this->automationLogger->record(
                $locked,
                'playoff_bracket_generated',
                $actorId,
                [
                    'format' => $format,
                    'team_count' => $teams->count(),
                    'match_count' => $matches->count(),
                    'third_place_match' => $thirdPlace,
                    'grand_final_reset' => $grandFinalReset,
                ],
            );

            return $locked->matches()
                ->where('stage', 'playoff')
                ->orderBy('round_number')
                ->orderBy('slot_index')
                ->get();
        });
    }

    /**
     * Advance winner and loser from a completed playoff match.
     * Safe to invoke multiple times (idempotent).
     */
    public function advanceFromCompletedMatch(OpenPlayMatch $match, ?int $actorId = null): void
    {
        if ($match->stage !== 'playoff' || $match->status !== MatchLifecycleStatus::Completed) {
            return;
        }

        if ($match->winner_side === null) {
            return;
        }

        $this->transaction(function () use ($match, $actorId): void {
            $locked = OpenPlayMatch::query()->lockForUpdate()->findOrFail($match->id);
            $session = OpenPlaySession::query()->lockForUpdate()->findOrFail($locked->open_play_session_id);

            $winnerSide = (int) $locked->winner_side;
            $winnerTeamId = $winnerSide === 0 ? $locked->team_a_playoff_id : $locked->team_b_playoff_id;
            $loserTeamId = $winnerSide === 0 ? $locked->team_b_playoff_id : $locked->team_a_playoff_id;
            $winnerPlayers = array_map('intval', $winnerSide === 0 ? ($locked->team_a ?? []) : ($locked->team_b ?? []));
            $loserPlayers = array_map('intval', $winnerSide === 0 ? ($locked->team_b ?? []) : ($locked->team_a ?? []));

            // Double Elimination Grand Final special logic
            if ($locked->bracket_side === 'grand_final') {
                $this->handleGrandFinalCompletion($session, $locked, $winnerSide, $winnerTeamId, $loserTeamId, $actorId);

                return;
            }

            if ($locked->bracket_side === 'grand_final_reset') {
                if ($loserTeamId !== null) {
                    OpenPlayTeam::query()->whereKey($loserTeamId)->update(['eliminated_at' => now()]);
                }
                $this->markChampionshipComplete($session, $winnerTeamId, $actorId);

                return;
            }

            // Advance winner to next match
            if ($locked->winner_next_match_id !== null && $locked->winner_next_side !== null) {
                $nextMatch = OpenPlayMatch::query()->lockForUpdate()->find($locked->winner_next_match_id);
                if ($nextMatch !== null) {
                    $this->placeTeamInSlot($nextMatch, (int) $locked->winner_next_side, $winnerTeamId, $winnerPlayers);
                }
            }

            // Route loser to lower bracket / third-place match, or mark eliminated
            if ($locked->loser_next_match_id !== null && $locked->loser_next_side !== null) {
                $loserNext = OpenPlayMatch::query()->lockForUpdate()->find($locked->loser_next_match_id);
                if ($loserNext !== null) {
                    $this->placeTeamInSlot($loserNext, (int) $locked->loser_next_side, $loserTeamId, $loserPlayers);
                }
            } elseif ($loserTeamId !== null) {
                OpenPlayTeam::query()->whereKey($loserTeamId)->update(['eliminated_at' => now()]);
            }

            // Check if all playoff matches are now complete
            $remaining = $session->matches()
                ->where('stage', 'playoff')
                ->whereNotIn('status', [
                    MatchLifecycleStatus::Completed->value,
                    MatchLifecycleStatus::Cancelled->value,
                    MatchLifecycleStatus::Voided->value,
                ])
                ->count();

            if ($remaining === 0) {
                $this->markChampionshipComplete($session, $winnerTeamId, $actorId);
            } else {
                $this->assignAvailableCourts($session);
            }

            $this->automationLogger->record(
                $session,
                'playoff_match_advanced',
                $actorId,
                [
                    'match_id' => $locked->id,
                    'bracket_side' => $locked->bracket_side,
                    'winner_team_id' => $winnerTeamId,
                    'loser_team_id' => $loserTeamId,
                ],
            );
        });
    }

    /**
     * Assign available session courts to any ready playoff matches that have both teams populated.
     */
    public function assignAvailableCourts(OpenPlaySession $session): void
    {
        $this->courtAllocator->initializeCourts($session);

        $readyMatches = $session->matches()
            ->where('stage', 'playoff')
            ->whereNull('court_id')
            ->where('is_bye', false)
            ->whereIn('status', [
                MatchLifecycleStatus::Generated->value,
                MatchLifecycleStatus::Reserved->value,
                MatchLifecycleStatus::Ready->value,
            ])
            ->orderBy('round_number')
            ->orderBy('slot_index')
            ->get()
            ->filter(fn (OpenPlayMatch $m): bool => ! empty($m->team_a) && ! empty($m->team_b));

        foreach ($readyMatches as $playoffMatch) {
            if ($this->courtAllocator->availableCourtCount($session) <= 0) {
                break;
            }

            $allocation = $this->courtAllocator->reserveCourt($session);
            $this->courtAllocator->assignCourt($allocation, $playoffMatch);
            $playoffMatch->transitionThroughTo(MatchLifecycleStatus::Called);
            $playoffMatch->called_at = now();
            $playoffMatch->save();
        }
    }

    /**
     * Build the frontend-ready playoff bracket payload including Championship Podium.
     *
     * @return array<string, mixed>
     */
    public function bracketPayload(OpenPlaySession $session): array
    {
        $playoffConfig = is_array($session->playoff_config) ? $session->playoff_config : [];
        $format = (string) ($playoffConfig['format'] ?? 'single_elimination');

        $teams = OpenPlayTeam::query()
            ->where('open_play_session_id', $session->id)
            ->where('is_playoff_team', true)
            ->with('members.participant.user')
            ->orderBy('seed')
            ->get();

        $teamMap = $teams->keyBy('id');

        $matches = $session->matches()
            ->where('stage', 'playoff')
            ->with(['court', 'scorerUser'])
            ->orderBy('round_number')
            ->orderBy('slot_index')
            ->get();

        $serializeTeam = function (?int $teamId) use ($teamMap): ?array {
            if ($teamId === null || ! $teamMap->has($teamId)) {
                return null;
            }
            /** @var OpenPlayTeam $t */
            $t = $teamMap->get($teamId);

            return [
                'id' => (string) $t->id,
                'name' => $t->name,
                'seed' => (int) $t->seed,
                'eliminated' => $t->eliminated_at !== null,
                'members' => $t->members->map(fn ($m): array => [
                    'participant_id' => (string) $m->open_play_participant_id,
                    'user_id' => (string) ($m->participant?->user_id ?? ''),
                    'name' => $m->participant?->user?->name ?? 'Player',
                ])->values()->all(),
            ];
        };

        $serializeMatch = function (OpenPlayMatch $m) use ($serializeTeam): array {
            return [
                'id' => (string) $m->id,
                'match_number' => (int) $m->match_number,
                'bracket_side' => $m->bracket_side ?? 'winners',
                'round_number' => (int) $m->round_number,
                'round_name' => $m->round_name ?? "Round {$m->round_number}",
                'slot_index' => (int) ($m->slot_index ?? 0),
                'status' => $m->status->value,
                'is_bye' => (bool) $m->is_bye,
                'court_id' => $m->court_id !== null ? (string) $m->court_id : null,
                'court_name' => $m->court?->name,
                'game_match_id' => $m->match_id !== null ? (string) $m->match_id : null,
                'team_a_playoff_id' => $m->team_a_playoff_id !== null ? (string) $m->team_a_playoff_id : null,
                'team_b_playoff_id' => $m->team_b_playoff_id !== null ? (string) $m->team_b_playoff_id : null,
                'team_a_info' => $serializeTeam($m->team_a_playoff_id),
                'team_b_info' => $serializeTeam($m->team_b_playoff_id),
                'score' => $m->score,
                'winner_side' => $m->winner_side,
                'winner_next_match_id' => $m->winner_next_match_id !== null ? (string) $m->winner_next_match_id : null,
                'loser_next_match_id' => $m->loser_next_match_id !== null ? (string) $m->loser_next_match_id : null,
            ];
        };

        $serialized = $matches->map($serializeMatch)->values();

        $winnersRounds = $serialized
            ->filter(fn (array $m): bool => $m['bracket_side'] === 'winners')
            ->groupBy('round_number')
            ->map(fn (Collection $group, $round): array => [
                'round_number' => (int) $round,
                'round_name' => $group->first()['round_name'],
                'matches' => $group->values()->all(),
            ])
            ->values()
            ->all();

        $losersRounds = $serialized
            ->filter(fn (array $m): bool => $m['bracket_side'] === 'losers')
            ->groupBy('round_number')
            ->map(fn (Collection $group, $round): array => [
                'round_number' => (int) $round,
                'round_name' => $group->first()['round_name'],
                'matches' => $group->values()->all(),
            ])
            ->values()
            ->all();

        $grandFinal = $serialized->first(fn (array $m): bool => $m['bracket_side'] === 'grand_final');
        $grandFinalReset = $serialized->first(fn (array $m): bool => $m['bracket_side'] === 'grand_final_reset');
        $thirdPlace = $serialized->first(fn (array $m): bool => $m['bracket_side'] === 'third_place');

        $podium = $this->computePodium($matches, $serializeTeam);

        return [
            'competition_stage' => $session->competitionStage()->value,
            'format' => $format,
            'teams' => $teams->map(fn (OpenPlayTeam $t): ?array => $serializeTeam($t->id))->values()->all(),
            'winners_rounds' => $winnersRounds,
            'losers_rounds' => $losersRounds,
            'grand_final' => $grandFinal,
            'grand_final_reset' => $grandFinalReset,
            'third_place' => $thirdPlace,
            'podium' => $podium,
        ];
    }

    /**
     * @param  Collection<int, OpenPlayTeam>  $teams
     * @return Collection<int, OpenPlayMatch>
     */
    private function buildChampionshipOnly(OpenPlaySession $session, Collection $teams, int $baseMatchNumber): Collection
    {
        $teamA = $teams->get(0);
        $teamB = $teams->get(1);

        $match = OpenPlayMatch::query()->create([
            'open_play_session_id' => $session->id,
            'round_number' => 1,
            'stage' => 'playoff',
            'bracket_side' => 'winners',
            'round_name' => 'Championship',
            'slot_index' => 1,
            'match_number' => $baseMatchNumber + 1,
            'team_a' => $this->memberParticipantIds($teamA),
            'team_b' => $this->memberParticipantIds($teamB),
            'team_a_playoff_id' => $teamA->id,
            'team_b_playoff_id' => $teamB->id,
            'status' => MatchLifecycleStatus::Generated->value,
            'version' => 1,
        ]);

        return collect([$match]);
    }

    /**
     * @param  Collection<int, OpenPlayTeam>  $teams
     * @return Collection<int, OpenPlayMatch>
     */
    private function buildSingleElimination(
        OpenPlaySession $session,
        Collection $teams,
        int $baseMatchNumber,
        bool $thirdPlace,
    ): Collection {
        $count = $teams->count();
        $bracketSize = 2;
        while ($bracketSize < $count) {
            $bracketSize *= 2;
        }

        $totalRounds = (int) log($bracketSize, 2);
        $seedOrder = $this->standardSeedOrder($bracketSize);

        /** @var array<int, list<OpenPlayMatch>> $rounds */
        $rounds = [];
        $allCreated = collect();
        $matchCounter = $baseMatchNumber;

        // Create rounds from Final (totalRounds) down to Round 1 so winner_next_match_id links cleanly
        for ($round = $totalRounds; $round >= 1; $round--) {
            $matchesInRound = intdiv($bracketSize, (int) pow(2, $round));
            $roundName = $this->singleElimRoundName($round, $totalRounds);
            $rounds[$round] = [];

            for ($slot = 0; $slot < $matchesInRound; $slot++) {
                $matchCounter++;
                $nextMatch = $round < $totalRounds ? $rounds[$round + 1][intdiv($slot, 2)] : null;
                $nextSide = $round < $totalRounds ? ($slot % 2) : null;

                $teamA = null;
                $teamB = null;
                $isBye = false;

                if ($round === 1) {
                    $seedA = $seedOrder[$slot * 2];
                    $seedB = $seedOrder[$slot * 2 + 1];
                    $teamA = $teams->get($seedA - 1);
                    $teamB = $teams->get($seedB - 1);
                    $isBye = ($teamA === null || $teamB === null);
                }

                $created = OpenPlayMatch::query()->create([
                    'open_play_session_id' => $session->id,
                    'round_number' => $round,
                    'stage' => 'playoff',
                    'bracket_side' => 'winners',
                    'round_name' => $roundName,
                    'slot_index' => $slot + 1,
                    'match_number' => $matchCounter,
                    'team_a' => $teamA ? $this->memberParticipantIds($teamA) : [],
                    'team_b' => $teamB ? $this->memberParticipantIds($teamB) : [],
                    'team_a_playoff_id' => $teamA?->id,
                    'team_b_playoff_id' => $teamB?->id,
                    'winner_next_match_id' => $nextMatch?->id,
                    'winner_next_side' => $nextSide,
                    'is_bye' => $isBye,
                    'status' => MatchLifecycleStatus::Generated->value,
                    'version' => 1,
                ]);

                $rounds[$round][$slot] = $created;
                $allCreated->push($created);
            }
        }

        // Optional Third-Place Match fed by losers of the Semifinals
        if ($thirdPlace && $totalRounds >= 2 && isset($rounds[$totalRounds - 1]) && count($rounds[$totalRounds - 1]) === 2) {
            $matchCounter++;
            $thirdMatch = OpenPlayMatch::query()->create([
                'open_play_session_id' => $session->id,
                'round_number' => $totalRounds,
                'stage' => 'playoff',
                'bracket_side' => 'third_place',
                'round_name' => 'Third Place',
                'slot_index' => 2,
                'match_number' => $matchCounter,
                'team_a' => [],
                'team_b' => [],
                'status' => MatchLifecycleStatus::Generated->value,
                'version' => 1,
            ]);

            $rounds[$totalRounds - 1][0]->update([
                'loser_next_match_id' => $thirdMatch->id,
                'loser_next_side' => 0,
            ]);
            $rounds[$totalRounds - 1][1]->update([
                'loser_next_match_id' => $thirdMatch->id,
                'loser_next_side' => 1,
            ]);

            $allCreated->push($thirdMatch);
        }

        return $allCreated;
    }

    /**
     * Build a true Double Elimination bracket (Upper + Lower + Grand Final + optional Reset).
     *
     * @param  Collection<int, OpenPlayTeam>  $teams
     * @return Collection<int, OpenPlayMatch>
     */
    private function buildDoubleElimination(
        OpenPlaySession $session,
        Collection $teams,
        int $baseMatchNumber,
        bool $grandFinalReset,
    ): Collection {
        if ($teams->count() < 4) {
            // Fewer than 4 teams gracefully uses single elimination / championship
            return $this->buildSingleElimination($session, $teams, $baseMatchNumber, false);
        }

        $count = $teams->count();
        $bracketSize = 4;
        while ($bracketSize < $count) {
            $bracketSize *= 2;
        }

        $upperRoundsCount = (int) log($bracketSize, 2);
        $seedOrder = $this->standardSeedOrder($bracketSize);
        $matchCounter = $baseMatchNumber;
        $allCreated = collect();

        // 1. Grand Final & optional Grand Final Reset
        $matchCounter++;
        $grandFinal = OpenPlayMatch::query()->create([
            'open_play_session_id' => $session->id,
            'round_number' => $upperRoundsCount + 1,
            'stage' => 'playoff',
            'bracket_side' => 'grand_final',
            'round_name' => 'Grand Final',
            'slot_index' => 1,
            'match_number' => $matchCounter,
            'team_a' => [],
            'team_b' => [],
            'status' => MatchLifecycleStatus::Generated->value,
            'version' => 1,
        ]);
        $allCreated->push($grandFinal);

        if ($grandFinalReset) {
            $matchCounter++;
            $resetMatch = OpenPlayMatch::query()->create([
                'open_play_session_id' => $session->id,
                'round_number' => $upperRoundsCount + 2,
                'stage' => 'playoff',
                'bracket_side' => 'grand_final_reset',
                'round_name' => 'Grand Final Reset',
                'slot_index' => 1,
                'match_number' => $matchCounter,
                'team_a' => [],
                'team_b' => [],
                'status' => MatchLifecycleStatus::Generated->value,
                'version' => 1,
            ]);
            $grandFinal->update([
                'winner_next_match_id' => $resetMatch->id,
                'winner_next_side' => 0,
            ]);
            $allCreated->push($resetMatch);
        }

        // 2. Upper Bracket (top-down from Upper Final to Round 1)
        /** @var array<int, list<OpenPlayMatch>> $upper */
        $upper = [];
        for ($r = $upperRoundsCount; $r >= 1; $r--) {
            $matchesInRound = intdiv($bracketSize, (int) pow(2, $r));
            $roundName = $r === $upperRoundsCount ? 'Upper Final' : "Upper Round {$r}";
            $upper[$r] = [];

            for ($slot = 0; $slot < $matchesInRound; $slot++) {
                $matchCounter++;
                $nextMatch = $r === $upperRoundsCount ? $grandFinal : $upper[$r + 1][intdiv($slot, 2)];
                $nextSide = $r === $upperRoundsCount ? 0 : ($slot % 2);

                $teamA = null;
                $teamB = null;
                $isBye = false;

                if ($r === 1) {
                    $teamA = $teams->get($seedOrder[$slot * 2] - 1);
                    $teamB = $teams->get($seedOrder[$slot * 2 + 1] - 1);
                    $isBye = ($teamA === null || $teamB === null);
                }

                $m = OpenPlayMatch::query()->create([
                    'open_play_session_id' => $session->id,
                    'round_number' => $r,
                    'stage' => 'playoff',
                    'bracket_side' => 'winners',
                    'round_name' => $roundName,
                    'slot_index' => $slot + 1,
                    'match_number' => $matchCounter,
                    'team_a' => $teamA ? $this->memberParticipantIds($teamA) : [],
                    'team_b' => $teamB ? $this->memberParticipantIds($teamB) : [],
                    'team_a_playoff_id' => $teamA?->id,
                    'team_b_playoff_id' => $teamB?->id,
                    'winner_next_match_id' => $nextMatch->id,
                    'winner_next_side' => $nextSide,
                    'is_bye' => $isBye,
                    'status' => MatchLifecycleStatus::Generated->value,
                    'version' => 1,
                ]);

                $upper[$r][$slot] = $m;
                $allCreated->push($m);
            }
        }

        // 3. Lower Bracket: (2 * (upperRoundsCount - 1)) rounds
        $lowerRoundsCount = 2 * ($upperRoundsCount - 1);
        /** @var array<int, list<OpenPlayMatch>> $lower */
        $lower = [];

        for ($lr = $lowerRoundsCount; $lr >= 1; $lr--) {
            // Pair of lower rounds share the same match count:
            // e.g. for bracketSize=4 (upperRounds=2, lowerRounds=2): LR2=1, LR1=1
            // e.g. for bracketSize=8 (upperRounds=3, lowerRounds=4): LR4=1, LR3=1, LR2=2, LR1=2
            $exponent = intdiv($lr + 1, 2) + 1;
            $matchesInRound = max(1, intdiv($bracketSize, (int) pow(2, $exponent)));
            $roundName = $lr === $lowerRoundsCount ? 'Lower Final' : "Lower Round {$lr}";
            $lower[$lr] = [];

            for ($slot = 0; $slot < $matchesInRound; $slot++) {
                $matchCounter++;

                if ($lr === $lowerRoundsCount) {
                    $nextMatch = $grandFinal;
                    $nextSide = 1;
                } elseif ($lr % 2 === 1) {
                    // Odd lower round feeds directly into same slot of next (even) lower round as side 0
                    $nextMatch = $lower[$lr + 1][$slot];
                    $nextSide = 0;
                } else {
                    // Even lower round halves into next (odd) lower round
                    $nextMatch = $lower[$lr + 1][intdiv($slot, 2)];
                    $nextSide = $slot % 2;
                }

                $m = OpenPlayMatch::query()->create([
                    'open_play_session_id' => $session->id,
                    'round_number' => $lr,
                    'stage' => 'playoff',
                    'bracket_side' => 'losers',
                    'round_name' => $roundName,
                    'slot_index' => $slot + 1,
                    'match_number' => $matchCounter,
                    'team_a' => [],
                    'team_b' => [],
                    'winner_next_match_id' => $nextMatch->id,
                    'winner_next_side' => $nextSide,
                    'status' => MatchLifecycleStatus::Generated->value,
                    'version' => 1,
                ]);

                $lower[$lr][$slot] = $m;
                $allCreated->push($m);
            }
        }

        // 4. Wire Upper Bracket losers into Lower Bracket slots
        // Upper Round 1 losers pair up in Lower Round 1
        foreach ($upper[1] as $slot => $upperMatch) {
            $target = $lower[1][intdiv($slot, 2)];
            $upperMatch->update([
                'loser_next_match_id' => $target->id,
                'loser_next_side' => $slot % 2,
            ]);
        }

        // Upper Round r (r >= 2) losers drop into even Lower Round (2 * (r - 1)) as side 1
        for ($r = 2; $r <= $upperRoundsCount; $r++) {
            $targetLowerRound = 2 * ($r - 1);
            $upperMatches = $upper[$r];
            // Reverse drop order to avoid immediate rematches
            $countInRound = count($upperMatches);
            foreach ($upperMatches as $slot => $upperMatch) {
                $targetSlot = ($countInRound - 1) - $slot;
                $target = $lower[$targetLowerRound][$targetSlot];
                $upperMatch->update([
                    'loser_next_match_id' => $target->id,
                    'loser_next_side' => 1,
                ]);
            }
        }

        return $allCreated;
    }

    /**
     * Resolve BYE matches in Round 1 immediately so real teams advance.
     */
    private function resolveByes(OpenPlaySession $session): void
    {
        $byes = $session->matches()
            ->where('stage', 'playoff')
            ->where('is_bye', true)
            ->where('status', MatchLifecycleStatus::Generated->value)
            ->get();

        foreach ($byes as $byeMatch) {
            $hasA = $byeMatch->team_a_playoff_id !== null;
            $hasB = $byeMatch->team_b_playoff_id !== null;

            if ($hasA && ! $hasB) {
                $byeMatch->winner_side = 0;
                $byeMatch->score = 'BYE';
                $byeMatch->status = MatchLifecycleStatus::Completed->value;
                $byeMatch->ended_at = now();
                $byeMatch->processed_at = now();
                $byeMatch->save();

                if ($byeMatch->winner_next_match_id !== null && $byeMatch->winner_next_side !== null) {
                    $next = OpenPlayMatch::query()->find($byeMatch->winner_next_match_id);
                    if ($next !== null) {
                        $this->placeTeamInSlot($next, (int) $byeMatch->winner_next_side, $byeMatch->team_a_playoff_id, $byeMatch->team_a ?? []);
                    }
                }
            } elseif (! $hasA && $hasB) {
                $byeMatch->winner_side = 1;
                $byeMatch->score = 'BYE';
                $byeMatch->status = MatchLifecycleStatus::Completed->value;
                $byeMatch->ended_at = now();
                $byeMatch->processed_at = now();
                $byeMatch->save();

                if ($byeMatch->winner_next_match_id !== null && $byeMatch->winner_next_side !== null) {
                    $next = OpenPlayMatch::query()->find($byeMatch->winner_next_match_id);
                    if ($next !== null) {
                        $this->placeTeamInSlot($next, (int) $byeMatch->winner_next_side, $byeMatch->team_b_playoff_id, $byeMatch->team_b ?? []);
                    }
                }
            }
        }
    }

    private function handleGrandFinalCompletion(
        OpenPlaySession $session,
        OpenPlayMatch $grandFinal,
        int $winnerSide,
        ?int $winnerTeamId,
        ?int $loserTeamId,
        ?int $actorId,
    ): void {
        $resetMatch = $grandFinal->winner_next_match_id !== null
            ? OpenPlayMatch::query()->lockForUpdate()->find($grandFinal->winner_next_match_id)
            : null;

        // Upper Bracket champion (side 0) wins Grand Final #1 -> championship decided!
        if ($winnerSide === 0 || $resetMatch === null) {
            if ($resetMatch !== null && ! $resetMatch->status->isTerminal()) {
                $resetMatch->status = MatchLifecycleStatus::Cancelled->value;
                $resetMatch->save();
            }

            if ($loserTeamId !== null) {
                OpenPlayTeam::query()->whereKey($loserTeamId)->update(['eliminated_at' => now()]);
            }

            $this->markChampionshipComplete($session, $winnerTeamId, $actorId);

            return;
        }

        // Lower Bracket champion (side 1) wins Grand Final #1 -> trigger Bracket Reset!
        $resetMatch->team_a = $grandFinal->team_a;
        $resetMatch->team_b = $grandFinal->team_b;
        $resetMatch->team_a_playoff_id = $grandFinal->team_a_playoff_id;
        $resetMatch->team_b_playoff_id = $grandFinal->team_b_playoff_id;
        $resetMatch->save();

        $this->assignAvailableCourts($session);

        $this->automationLogger->record(
            $session,
            'grand_final_reset_triggered',
            $actorId,
            [
                'grand_final_id' => $grandFinal->id,
                'reset_match_id' => $resetMatch->id,
            ],
        );
    }

    private function markChampionshipComplete(OpenPlaySession $session, ?int $championTeamId, ?int $actorId): void
    {
        $session->competition_stage = CompetitionStage::Completed->value;
        $session->save();

        $this->automationLogger->record(
            $session,
            'championship_completed',
            $actorId,
            ['champion_team_id' => $championTeamId],
        );
    }

    /**
     * @param  list<int>  $playerIds
     */
    private function placeTeamInSlot(OpenPlayMatch $target, int $side, ?int $teamId, array $playerIds): void
    {
        if ($side === 0) {
            $target->team_a = array_values(array_map('intval', $playerIds));
            $target->team_a_playoff_id = $teamId;
        } else {
            $target->team_b = array_values(array_map('intval', $playerIds));
            $target->team_b_playoff_id = $teamId;
        }

        $target->save();
    }

    /**
     * @return list<int>
     */
    private function memberParticipantIds(OpenPlayTeam $team): array
    {
        $team->loadMissing('members');

        return $team->members
            ->pluck('open_play_participant_id')
            ->map(fn ($id): int => (int) $id)
            ->values()
            ->all();
    }

    /**
     * Standard tournament seeding order for any power-of-two bracket size.
     * E.g. 4 => [1,4,2,3], 8 => [1,8,4,5,2,7,3,6].
     *
     * @return list<int>
     */
    private function standardSeedOrder(int $size): array
    {
        $seeds = [1, 2];
        $currentSize = 2;

        while ($currentSize < $size) {
            $nextSize = $currentSize * 2;
            $expanded = [];
            foreach ($seeds as $seed) {
                $expanded[] = $seed;
                $expanded[] = $nextSize + 1 - $seed;
            }
            $seeds = $expanded;
            $currentSize = $nextSize;
        }

        return $seeds;
    }

    private function singleElimRoundName(int $round, int $totalRounds): string
    {
        $remaining = $totalRounds - $round;

        return match ($remaining) {
            0 => 'Championship',
            1 => 'Semifinals',
            2 => 'Quarterfinals',
            3 => 'Round of 16',
            default => "Round {$round}",
        };
    }

    /**
     * Determine 1st, 2nd, and 3rd place teams once finals conclude.
     *
     * @param  Collection<int, OpenPlayMatch>  $matches
     * @param  callable(?int): ?array<string, mixed>  $serializeTeam
     * @return array{first: ?array<string, mixed>, second: ?array<string, mixed>, third: ?array<string, mixed>}
     */
    private function computePodium(Collection $matches, callable $serializeTeam): array
    {
        $first = null;
        $second = null;
        $third = null;

        $reset = $matches->first(fn (OpenPlayMatch $m): bool => $m->bracket_side === 'grand_final_reset' && $m->status === MatchLifecycleStatus::Completed);
        $grandFinal = $matches->first(fn (OpenPlayMatch $m): bool => $m->bracket_side === 'grand_final' && $m->status === MatchLifecycleStatus::Completed);

        $championship = $reset ?? $grandFinal;

        if ($championship === null) {
            $winnersFinal = $matches
                ->filter(fn (OpenPlayMatch $m): bool => $m->bracket_side === 'winners' && $m->winner_next_match_id === null && $m->status === MatchLifecycleStatus::Completed)
                ->first();
            $championship = $winnersFinal;
        }

        if ($championship !== null && $championship->winner_side !== null) {
            $firstId = $championship->winner_side === 0 ? $championship->team_a_playoff_id : $championship->team_b_playoff_id;
            $secondId = $championship->winner_side === 0 ? $championship->team_b_playoff_id : $championship->team_a_playoff_id;
            $first = $serializeTeam($firstId);
            $second = $serializeTeam($secondId);
        }

        $thirdMatch = $matches->first(fn (OpenPlayMatch $m): bool => $m->bracket_side === 'third_place' && $m->status === MatchLifecycleStatus::Completed);
        if ($thirdMatch !== null && $thirdMatch->winner_side !== null) {
            $thirdId = $thirdMatch->winner_side === 0 ? $thirdMatch->team_a_playoff_id : $thirdMatch->team_b_playoff_id;
            $third = $serializeTeam($thirdId);
        } else {
            // For Double Elimination, Lower Final loser is 3rd place.
            $lowerFinal = $matches->first(fn (OpenPlayMatch $m): bool => $m->bracket_side === 'losers' && $m->round_name === 'Lower Final' && $m->status === MatchLifecycleStatus::Completed);
            if ($lowerFinal !== null && $lowerFinal->winner_side !== null) {
                $thirdId = $lowerFinal->winner_side === 0 ? $lowerFinal->team_b_playoff_id : $lowerFinal->team_a_playoff_id;
                $third = $serializeTeam($thirdId);
            }
        }

        return [
            'first' => $first,
            'second' => $second,
            'third' => $third,
        ];
    }
}
