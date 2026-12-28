<?php

namespace App\Services\OpenPlay;

use App\Enums\CompetitionStage;
use App\Enums\MatchLifecycleStatus;
use App\Enums\ParticipantState;
use App\Models\OpenPlayGroup;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Models\OpenPlayTeam;
use App\Support\Compat\Contract;
use App\Support\OpenPlay\GroupPlayoffs;
use App\Support\OpenPlay\ResultConflictException;
use App\Support\OpenPlay\RetriesTransactions;
use Illuminate\Database\Eloquent\Relations\HasMany;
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
        private readonly QualificationService $qualificationService,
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
        ?OpenPlayGroup $group = null,
    ): Collection {
        return $this->transaction(function () use ($session, $actorId, $overrideQualifyCount, $pairingStrategy, $group): Collection {
            $locked = OpenPlaySession::query()->lockForUpdate()->findOrFail($session->id);
            $group = $group === null ? null : OpenPlayGroup::query()->with('courts')->lockForUpdate()->findOrFail($group->id);

            $existingPlayoffMatches = $this->playoffMatches($locked, $group)
                ->whereNotIn('status', [MatchLifecycleStatus::Cancelled->value, MatchLifecycleStatus::Voided->value])
                ->exists();

            if ($existingPlayoffMatches) {
                throw new RuntimeException($group === null ? 'This session already has a playoff bracket.' : "{$group->name} already has a playoff bracket.");
            }

            $this->qualificationService->checkScope($locked, $group);

            $teams = OpenPlayTeam::query()
                ->where('open_play_session_id', $locked->id)
                ->where('open_play_group_id', $group?->id)
                ->where('is_playoff_team', true)
                ->with('members')
                ->orderBy('seed')
                ->get();

            if ($teams->isEmpty() || $overrideQualifyCount !== null) {
                $teams = $this->teamGenerator->generateTeams($locked, $pairingStrategy, $actorId, $overrideQualifyCount, $group);
            }

            if ($teams->count() < 2) {
                throw new RuntimeException('You need at least 2 playoff teams to make a bracket.');
            }

            $playoffConfig = GroupPlayoffs::config($locked, $group);
            $format = (string) ($playoffConfig['format'] ?? 'single_elimination');
            $thirdPlace = (bool) ($playoffConfig['third_place_match'] ?? false);
            $grandFinalReset = (bool) ($playoffConfig['grand_final_reset'] ?? true);

            $baseMatchNumber = (int) ($locked->matches()->max('match_number') ?? 0);

            $matches = match ($format) {
                'championship_only' => $this->buildChampionshipOnly($locked, $teams->take(2)->values(), $baseMatchNumber),
                'double_elimination' => $this->buildDoubleElimination($locked, $teams, $baseMatchNumber, $grandFinalReset),
                default => $this->buildSingleElimination($locked, $teams, $baseMatchNumber, $thirdPlace),
            };

            if ($group !== null) {
                OpenPlayMatch::query()->whereIn('id', $matches->pluck('id'))->update(['open_play_group_id' => $group->id]);
            }

            $this->moveTo($locked, $group, CompetitionStage::Playoffs);

            // Resolve Round 1 BYEs immediately so recipients advance cleanly.
            $this->resolveByes($locked, $group);
            $this->settleMissingOpponents($locked, $group);

            // Auto-assign any free session courts to ready playoff matches.
            $this->assignAvailableCourts($locked, $group);

            $this->automationLogger->record(
                $locked,
                'playoff_bracket_generated',
                $actorId,
                [
                    'format' => $format,
                    'group' => $group?->name,
                    'team_count' => $teams->count(),
                    'match_count' => $matches->count(),
                    'third_place_match' => $thirdPlace,
                    'grand_final_reset' => $grandFinalReset,
                ],
            );

            return $this->playoffMatches($locked, $group)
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
            $group = $this->groupOf($locked);

            $winnerSide = (int) $locked->winner_side;
            $winnerTeamId = $winnerSide === 0 ? $locked->team_a_playoff_id : $locked->team_b_playoff_id;
            $loserTeamId = $winnerSide === 0 ? $locked->team_b_playoff_id : $locked->team_a_playoff_id;
            $winnerPlayers = array_map('intval', $winnerSide === 0 ? ($locked->team_a ?? []) : ($locked->team_b ?? []));
            $loserPlayers = array_map('intval', $winnerSide === 0 ? ($locked->team_b ?? []) : ($locked->team_a ?? []));

            // Double Elimination Grand Final special logic
            if ($locked->bracket_side === 'grand_final') {
                $this->handleGrandFinalCompletion($session, $group, $locked, $winnerSide, $winnerTeamId, $loserTeamId, $actorId);

                return;
            }

            if ($locked->bracket_side === 'grand_final_reset') {
                if ($loserTeamId !== null) {
                    OpenPlayTeam::query()->whereKey($loserTeamId)->update(['eliminated_at' => now()]);
                }
                $this->markChampionshipComplete($session, $group, $winnerTeamId, $actorId);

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

            $this->settleMissingOpponents($session, $group);

            // Check if all playoff matches are now complete
            $remaining = $this->playoffMatches($session, $group)
                ->whereNotIn('status', [
                    MatchLifecycleStatus::Completed->value,
                    MatchLifecycleStatus::Cancelled->value,
                    MatchLifecycleStatus::Voided->value,
                ])
                ->count();

            if ($remaining === 0) {
                // A third-place match can finish last, so read the final itself.
                $this->markChampionshipComplete($session, $group, $this->championTeamId($session, $group), $actorId);
            } else {
                $this->assignAvailableCourts($session, $group);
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
     * Take back what a finished playoff match sent on, so another winner can
     * be recorded. Later matches that haven't started give up their court and
     * the team they received.
     *
     * @throws ResultConflictException When a later match already started or ended.
     */
    public function undoAdvancement(OpenPlayMatch $match): void
    {
        $this->transaction(function () use ($match): void {
            $session = OpenPlaySession::query()->lockForUpdate()->findOrFail($match->open_play_session_id);
            $loserTeamId = (int) $match->winner_side === 0 ? $match->team_b_playoff_id : $match->team_a_playoff_id;

            if ($match->bracket_side === 'grand_final') {
                $this->reopenGrandFinalReset($match);
            } else {
                $this->clearSlot($match->winner_next_match_id, $match->winner_next_side);
                $this->clearSlot($match->loser_next_match_id, $match->loser_next_side);
            }

            if ($loserTeamId !== null) {
                OpenPlayTeam::query()->whereKey($loserTeamId)->update(['eliminated_at' => null]);
            }

            $group = $this->groupOf($match);

            if (($group ?? $session)->competitionStage() === CompetitionStage::Completed) {
                $this->moveTo($session, $group, CompetitionStage::Playoffs);
            }
        });
    }

    /**
     * Empty one place in a later match.
     */
    private function clearSlot(?int $matchId, ?int $side): void
    {
        $next = $matchId === null || $side === null
            ? null
            : OpenPlayMatch::query()->lockForUpdate()->find($matchId);

        if ($next === null) {
            return;
        }

        if ($next->is_bye) {
            // The team went straight through here, so take it back further on too.
            $this->clearSlot($next->winner_next_match_id, $next->winner_next_side);
            $next->is_bye = false;
            $next->winner_side = null;
            $next->score = null;
            $next->ended_at = null;
            $next->processed_at = null;
        } else {
            $this->releaseUnstartedMatch($next);
        }

        $next->status = MatchLifecycleStatus::Generated->value;

        if ($side === 0) {
            $next->team_a = [];
            $next->team_a_playoff_id = null;
        } else {
            $next->team_b = [];
            $next->team_b_playoff_id = null;
        }

        $next->save();
    }

    /**
     * Put the deciding match of a double elimination final back to waiting.
     */
    private function reopenGrandFinalReset(OpenPlayMatch $grandFinal): void
    {
        $reset = $grandFinal->winner_next_match_id === null
            ? null
            : OpenPlayMatch::query()->lockForUpdate()->find($grandFinal->winner_next_match_id);

        if ($reset === null) {
            return;
        }

        // The upper bracket champion won, so the deciding match was called off.
        $wasCalledOff = (int) $grandFinal->winner_side === 0 && $reset->status === MatchLifecycleStatus::Cancelled;

        if (! $wasCalledOff) {
            $this->releaseUnstartedMatch($reset);
        }

        $reset->status = MatchLifecycleStatus::Generated->value;
        $reset->team_a = [];
        $reset->team_b = [];
        $reset->team_a_playoff_id = null;
        $reset->team_b_playoff_id = null;
        $reset->save();
    }

    /**
     * Free the court and players of a match that was called but not started.
     *
     * @throws ResultConflictException When the match already started or ended.
     */
    private function releaseUnstartedMatch(OpenPlayMatch $match): void
    {
        if (! $match->status->isPreStart()) {
            throw new ResultConflictException("The bracket already moved past this match, so its winner can't be changed. You can still correct the score.");
        }

        $allocation = $this->courtAllocator->findByMatch($match);

        if ($allocation !== null) {
            $this->courtAllocator->releaseCourt($allocation);
        }

        OpenPlayParticipant::query()
            ->where('open_play_session_id', $match->open_play_session_id)
            ->whereIn('id', $match->allPlayerIds())
            ->whereIn('participant_state', [
                ParticipantState::Reserved->value,
                ParticipantState::Called->value,
                ParticipantState::OnCourt->value,
            ])
            ->get()
            ->each(fn (OpenPlayParticipant $participant) => $participant->transitionThroughTo(ParticipantState::Waiting));

        $match->court_id = null;
        $match->called_at = null;
        $match->queued_next_at = null;
    }

    /** Give every bracket being played the courts that just became free to it. */
    public function fillCourts(OpenPlaySession $session): void
    {
        if (! $session->status->acceptsMatchmaking()) {
            return;
        }

        if ($session->competitionStage() === CompetitionStage::Playoffs) {
            $this->assignAvailableCourts($session);
        }

        OpenPlayGroup::query()
            ->where('open_play_session_id', $session->id)
            ->where('competition_stage', CompetitionStage::Playoffs->value)
            ->with('courts')
            ->orderBy('sort_order')
            ->get()
            ->each(fn (OpenPlayGroup $group) => $this->assignAvailableCourts($session, $group));
    }

    /**
     * Assign free courts to any ready playoff matches that have both teams populated.
     * A group's bracket stays on the group's own courts.
     */
    public function assignAvailableCourts(OpenPlaySession $session, ?OpenPlayGroup $group = null): void
    {
        $this->courtAllocator->initializeCourts($session);
        $courtIds = $group?->courtIds();

        $readyMatches = $this->playoffMatches($session, $group)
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
            if ($this->courtAllocator->availableCourtCount($session, $courtIds) <= 0) {
                break;
            }

            $allocation = $this->courtAllocator->reserveCourt($session, null, $courtIds);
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
    public function bracketPayload(OpenPlaySession $session, ?OpenPlayGroup $group = null): array
    {
        $playoffConfig = GroupPlayoffs::config($session, $group);
        $format = (string) ($playoffConfig['format'] ?? 'single_elimination');

        $teams = OpenPlayTeam::query()
            ->where('open_play_session_id', $session->id)
            ->where('open_play_group_id', $group?->id)
            ->where('is_playoff_team', true)
            ->with('members.participant.user.playerProfile')
            ->orderBy('seed')
            ->get();

        $teamMap = $teams->keyBy('id');

        $matches = $this->playoffMatches($session, $group)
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
                ] + Contract::avatarFields($m->participant?->user))->values()->all(),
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
            'group_id' => $group === null ? null : (string) $group->id,
            'name' => $group === null ? null : ($playoffConfig['name'] ?? "{$group->name} playoffs"),
            'competition_stage' => ($group ?? $session)->competitionStage()->value,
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
    private function resolveByes(OpenPlaySession $session, ?OpenPlayGroup $group): void
    {
        $byes = $this->playoffMatches($session, $group)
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

    /**
     * Finish lower bracket and third-place matches that can never get a second
     * team. An upper bracket bye has no loser to send down, so with 5, 6 or 7
     * teams some of these places stay empty and would block the bracket.
     */
    private function settleMissingOpponents(OpenPlaySession $session, ?OpenPlayGroup $group): void
    {
        do {
            $changed = false;
            $matches = $this->playoffMatches($session, $group)->orderBy('id')->get();

            foreach ($matches as $match) {
                if (! in_array($match->bracket_side, ['losers', 'third_place'], true) || ! $match->status->isPreStart()) {
                    continue;
                }

                $hasTeam = [$match->team_a_playoff_id !== null, $match->team_b_playoff_id !== null];
                $canGetTeam = [
                    $this->canStillReceiveTeam($matches, $match, 0),
                    $this->canStillReceiveTeam($matches, $match, 1),
                ];

                if ($hasTeam === [true, true] || $canGetTeam[0] || $canGetTeam[1]) {
                    continue;
                }

                $match->is_bye = true;
                $match->ended_at = now();
                $match->processed_at = now();

                if ($hasTeam === [false, false]) {
                    $match->status = MatchLifecycleStatus::Cancelled->value;
                    $match->save();
                } else {
                    $winnerSide = $hasTeam[0] ? 0 : 1;
                    $match->winner_side = $winnerSide;
                    $match->score = 'BYE';
                    $match->status = MatchLifecycleStatus::Completed->value;
                    $match->save();

                    $next = $match->winner_next_match_id === null
                        ? null
                        : OpenPlayMatch::query()->lockForUpdate()->find($match->winner_next_match_id);

                    if ($next !== null) {
                        $this->placeTeamInSlot(
                            $next,
                            (int) $match->winner_next_side,
                            $winnerSide === 0 ? $match->team_a_playoff_id : $match->team_b_playoff_id,
                            ($winnerSide === 0 ? $match->team_a : $match->team_b) ?? [],
                        );
                    }
                }

                // Later rounds read the places this just changed.
                $changed = true;

                break;
            }
        } while ($changed);
    }

    /**
     * Whether an earlier match can still send a team to an empty place.
     *
     * @param  Collection<int, OpenPlayMatch>  $matches
     */
    private function canStillReceiveTeam(Collection $matches, OpenPlayMatch $target, int $side): bool
    {
        if (($side === 0 ? $target->team_a_playoff_id : $target->team_b_playoff_id) !== null) {
            return false;
        }

        return $matches->contains(function (OpenPlayMatch $feeder) use ($target, $side): bool {
            $sendsWinner = (int) $feeder->winner_next_match_id === (int) $target->id
                && (int) $feeder->winner_next_side === $side;
            $sendsLoser = (int) $feeder->loser_next_match_id === (int) $target->id
                && (int) $feeder->loser_next_side === $side;

            // A bye never has a loser, and a match closed as a bye has already
            // sent its winner on. Any other feeder may still deliver a team.
            return ($sendsWinner || $sendsLoser) && ! $feeder->is_bye;
        });
    }

    private function handleGrandFinalCompletion(
        OpenPlaySession $session,
        ?OpenPlayGroup $group,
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

            $this->markChampionshipComplete($session, $group, $winnerTeamId, $actorId);

            return;
        }

        // The deciding match is already under way or over, so leave it alone.
        if (! $resetMatch->status->isPreStart()) {
            return;
        }

        // Lower Bracket champion (side 1) wins Grand Final #1 -> trigger Bracket Reset!
        $resetMatch->team_a = $grandFinal->team_a;
        $resetMatch->team_b = $grandFinal->team_b;
        $resetMatch->team_a_playoff_id = $grandFinal->team_a_playoff_id;
        $resetMatch->team_b_playoff_id = $grandFinal->team_b_playoff_id;
        $resetMatch->save();

        $this->assignAvailableCourts($session, $group);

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

    /**
     * One bracket's matches: a skill group's, or the session's own.
     *
     * @return HasMany<OpenPlayMatch, OpenPlaySession>
     */
    private function playoffMatches(OpenPlaySession $session, ?OpenPlayGroup $group): HasMany
    {
        return $session->matches()
            ->where('stage', 'playoff')
            ->where('open_play_group_id', $group?->id);
    }

    private function groupOf(OpenPlayMatch $match): ?OpenPlayGroup
    {
        return $match->open_play_group_id === null
            ? null
            : OpenPlayGroup::query()->with('courts')->find($match->open_play_group_id);
    }

    /** A group in its playoffs never stops the other groups' games. */
    private function moveTo(OpenPlaySession $session, ?OpenPlayGroup $group, CompetitionStage $stage): void
    {
        $scope = $group ?? $session;
        $scope->competition_stage = $stage->value;
        $scope->save();
    }

    private function markChampionshipComplete(OpenPlaySession $session, ?OpenPlayGroup $group, ?int $championTeamId, ?int $actorId): void
    {
        $this->moveTo($session, $group, CompetitionStage::Completed);

        $this->automationLogger->record(
            $session,
            'championship_completed',
            $actorId,
            ['champion_team_id' => $championTeamId, 'group' => $group?->name],
        );
    }

    private function championTeamId(OpenPlaySession $session, ?OpenPlayGroup $group): ?int
    {
        $final = $this->championshipMatch($this->playoffMatches($session, $group)->get());

        if ($final?->winner_side === null) {
            return null;
        }

        return $final->winner_side === 0 ? $final->team_a_playoff_id : $final->team_b_playoff_id;
    }

    /**
     * The finished match that decided the title, if it was played.
     *
     * @param  Collection<int, OpenPlayMatch>  $matches
     */
    private function championshipMatch(Collection $matches): ?OpenPlayMatch
    {
        $finished = $matches->filter(fn (OpenPlayMatch $m): bool => $m->status === MatchLifecycleStatus::Completed);

        return $finished->first(fn (OpenPlayMatch $m): bool => $m->bracket_side === 'grand_final_reset')
            ?? $finished->first(fn (OpenPlayMatch $m): bool => $m->bracket_side === 'grand_final')
            ?? $finished->first(fn (OpenPlayMatch $m): bool => $m->bracket_side === 'winners' && $m->winner_next_match_id === null);
    }

    /**
     * @param  list<int>  $playerIds
     */
    private function placeTeamInSlot(OpenPlayMatch $target, int $side, ?int $teamId, array $playerIds): void
    {
        // Teams never change once a match has started or finished.
        if (! $target->status->isPreStart()) {
            return;
        }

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

        $championship = $this->championshipMatch($matches);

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
