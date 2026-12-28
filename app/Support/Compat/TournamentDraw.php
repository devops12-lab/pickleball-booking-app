<?php

namespace App\Support\Compat;

use App\Models\Court;
use App\Models\GameMatch;
use App\Models\MatchPlayer;
use App\Models\Tournament;
use App\Models\TournamentCategory;
use App\Models\TournamentMatch;
use App\Models\TournamentParticipant;
use App\Services\UmpireAssignmentManager;
use App\Support\Tournaments\CourtRules;
use App\Support\Tournaments\Divisions;
use App\Support\Tournaments\DrawFormats;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Builds the bracket/draw rows for a tournament using the same seed order and
 * round-robin rules as packages/api/src/bracket.ts.
 */
class TournamentDraw
{
    private static int $courtCursor = 0;

    private static bool $drawing = false;

    private static ?Tournament $activeTournament = null;

    /** @var array<int, TournamentParticipant> */
    private static array $activeParticipants = [];

    private static ?CourtRules $activeRules = null;

    /** @var array<int, int> Matches given to each court while a draw is made. */
    private static array $activeLoad = [];

    /**
     * Make the draw of the tournament, or of one of its divisions. Divisions
     * after the first carry on where the last court was given out.
     *
     * @param  Collection<int, TournamentParticipant>  $entries
     */
    public static function build(
        Tournament $tournament,
        Collection $entries,
        ?TournamentCategory $division = null,
        bool $isFirst = true,
    ): void {
        if ($isFirst) {
            self::$courtCursor = 0;
            self::$activeLoad = [];
        }

        $seeded = $entries->values();
        self::$drawing = true;
        self::$activeTournament = $tournament;
        self::$activeParticipants = [];
        foreach ($seeded as $entry) {
            self::$activeParticipants[(int) $entry->id] = $entry;
        }
        self::$activeRules = CourtRules::of($tournament);

        try {
            $format = CompetitionView::format($division?->format ?? $tournament->format);

            match (true) {
                $format === DrawFormats::ROUND_ROBIN => self::roundRobin($tournament, $division, $seeded, 'round_robin', null),
                DrawFormats::hasPools($format) => self::pools($tournament, $division, $seeded),
                default => self::bracket($tournament, $division, $seeded),
            };
        } finally {
            self::$drawing = false;
            self::$activeTournament = null;
            self::$activeParticipants = [];
            self::$activeRules = null;
        }
    }

    /** The matches of one draw: a division's, or all of them when there are none. */
    private static function slots(int $tournamentId, ?int $divisionId): Builder
    {
        return TournamentMatch::query()
            ->where('tournament_id', $tournamentId)
            ->when($divisionId !== null, fn (Builder $query) => $query->where('tournament_category_id', $divisionId));
    }

    private static function divisionOf(TournamentMatch $slot, Tournament $tournament): ?TournamentCategory
    {
        return Divisions::find($tournament, $slot->tournament_category_id);
    }

    /**
     * @param  Collection<int, TournamentParticipant>  $seeded
     */
    private static function bracket(Tournament $tournament, ?TournamentCategory $division, Collection $seeded): void
    {
        $format = CompetitionView::format($division?->format ?? $tournament->format);

        DrawFormats::isDouble($format)
            ? self::doubleElimination($tournament, $division, $seeded)
            : self::knockout($tournament, $division, $seeded);
    }

    /**
     * The winners bracket is seeded like a single elimination. A first loss drops
     * a team into the losers bracket, whose winner plays the grand final. When
     * that team wins it, both have lost once and the reset match decides.
     *
     * @param  Collection<int, TournamentParticipant>  $seeded
     */
    private static function doubleElimination(Tournament $tournament, ?TournamentCategory $division, Collection $seeded): void
    {
        $size = self::bracketSize($seeded->count());
        $rounds = (int) round(log($size, 2));
        $losersRounds = ($rounds - 1) * 2;
        $slotFor = fn (string $side, int $round, int $slot): TournamentMatch => self::create(
            $tournament,
            $division,
            'knockout',
            null,
            $round,
            $slot,
            $side,
            DrawFormats::doubleRoundName($side, $round, $rounds, $losersRounds),
        );
        /** @var array<int, list<TournamentMatch>> $winners */
        $winners = [];
        /** @var array<int, list<TournamentMatch>> $losers */
        $losers = [];

        for ($round = 1; $round <= $rounds; $round++) {
            for ($slot = 0; $slot < intdiv($size, 2 ** $round); $slot++) {
                $winners[$round][$slot] = $slotFor('winners', $round, $slot + 1);
            }
        }

        for ($round = 1; $round <= $losersRounds; $round++) {
            for ($slot = 0; $slot < intdiv($size, 2 ** (intdiv($round + 1, 2) + 1)); $slot++) {
                $losers[$round][$slot] = $slotFor('losers', $round, $slot + 1);
            }
        }

        $final = $slotFor('grand_final', $rounds + 1, 1);

        if ($division?->grand_final_reset ?? $tournament->grand_final_reset ?? true) {
            $slotFor('grand_final_reset', $rounds + 2, 1);
        }

        foreach ($winners as $round => $matches) {
            foreach ($matches as $slot => $match) {
                $next = $round < $rounds ? $winners[$round + 1][intdiv($slot, 2)] : $final;
                $match->next_match_id = $next->id;
                $match->next_side = $round < $rounds ? $slot % 2 : 0;

                if ($losersRounds === 0) {
                    // With two teams the loser goes straight to the grand final.
                    $drop = $final;
                    $side = 1;
                } elseif ($round === 1) {
                    $drop = $losers[1][intdiv($slot, 2)];
                    $side = $slot % 2;
                } else {
                    $row = $losers[($round - 1) * 2];
                    // Every other round drops in from the far end, so teams that just met don't meet again.
                    $drop = $row[$round % 2 === 0 ? count($row) - 1 - $slot : $slot];
                    $side = 1;
                }

                $match->loser_next_match_id = $drop->id;
                $match->loser_next_side = $side;
                $match->save();
            }
        }

        foreach ($losers as $round => $matches) {
            foreach ($matches as $slot => $match) {
                $row = $losers[$round + 1] ?? null;
                $isSameSize = $row !== null && count($row) === count($matches);
                $match->next_match_id = $row === null ? $final->id : $row[$isSameSize ? $slot : intdiv($slot, 2)]->id;
                $match->next_side = $row === null ? 1 : ($isSameSize ? 0 : $slot % 2);
                $match->save();
            }
        }

        self::seat($winners, $seeded, $size);
        self::settleMissingOpponents((int) $tournament->id, $division === null ? null : (int) $division->id);
    }

    /**
     * Put the seeds in the first round, then move on whoever has no opponent.
     *
     * @param  array<int, array<int, TournamentMatch>>  $roundsMap
     * @param  Collection<int, TournamentParticipant>  $seeded
     */
    private static function seat(array $roundsMap, Collection $seeded, int $size): void
    {
        $order = self::seedOrder($size);

        foreach ($roundsMap[1] as $slot => $match) {
            $first = $order[$slot * 2] ?? null;
            $second = $order[$slot * 2 + 1] ?? null;

            $match->participant1_id = $first !== null && $first <= $seeded->count()
                ? $seeded[$first - 1]->id
                : null;
            $match->participant2_id = $second !== null && $second <= $seeded->count()
                ? $seeded[$second - 1]->id
                : null;
            self::fill($match);
        }

        // A bye moves its player forward immediately, including byes created
        // by another bye in the next round.
        foreach ($roundsMap as $matches) {
            foreach ($matches as $match) {
                if ($match->winner_id !== null) {
                    self::advance($match);
                }
            }
        }
    }

    /**
     * A bye has no loser to drop, so a losers bracket match can be left with one
     * team, or none. The team goes through and the match isn't played.
     */
    private static function settleMissingOpponents(int $tournamentId, ?int $divisionId): void
    {
        do {
            $slots = self::slots($tournamentId, $divisionId)->where('stage', 'knockout')->orderBy('id')->get();
            $short = $slots->first(fn (TournamentMatch $slot): bool => $slot->bracket_side === 'losers'
                && $slot->winner_id === null
                && ! $slot->bye
                && ($slot->participant1_id === null || $slot->participant2_id === null)
                && ! self::canStillFill($slots, $slot, 0)
                && ! self::canStillFill($slots, $slot, 1));

            if ($short === null) {
                return;
            }

            $short->bye = true;
            $short->winner_id = $short->participant1_id ?? $short->participant2_id;
            $short->status = $short->winner_id === null ? 'cancelled' : 'bye';
            $short->save();

            if ($short->winner_id !== null) {
                self::advance($short);
            }
        } while (true);
    }

    /**
     * Whether an earlier match can still send a team to an empty place.
     *
     * @param  Collection<int, TournamentMatch>  $slots
     */
    private static function canStillFill(Collection $slots, TournamentMatch $target, int $side): bool
    {
        if (($side === 0 ? $target->participant1_id : $target->participant2_id) !== null) {
            return false;
        }

        return $slots->contains(fn (TournamentMatch $feeder): bool => ! $feeder->bye && (
            ((int) $feeder->next_match_id === (int) $target->id && (int) $feeder->next_side === $side)
            || ((int) $feeder->loser_next_match_id === (int) $target->id && (int) $feeder->loser_next_side === $side)
        ));
    }

    /**
     * @param  Collection<int, TournamentParticipant>  $seeded
     */
    private static function knockout(Tournament $tournament, ?TournamentCategory $division, Collection $seeded): void
    {
        $size = self::bracketSize($seeded->count());
        $rounds = (int) round(log($size, 2));
        /** @var array<int, array<int, TournamentMatch>> $roundsMap */
        $roundsMap = [];

        for ($round = 1; $round <= $rounds; $round++) {
            $count = intdiv($size, 2 ** $round);
            for ($slot = 0; $slot < $count; $slot++) {
                $roundsMap[$round][$slot] = self::create($tournament, $division, 'knockout', null, $round, $slot + 1);
            }
        }

        foreach ($roundsMap as $round => $matches) {
            if ($round === $rounds) {
                continue;
            }

            foreach ($matches as $slot => $match) {
                $next = $roundsMap[$round + 1][intdiv($slot, 2)];
                $match->next_match_id = $next->id;
                $match->next_side = $slot % 2;
                $match->save();
            }
        }

        self::seat($roundsMap, $seeded, $size);
    }

    /**
     * @param  Collection<int, TournamentParticipant>  $seeded
     */
    private static function pools(Tournament $tournament, ?TournamentCategory $division, Collection $seeded): void
    {
        $pools = max(2, min(4, (int) ($division?->pools ?? $tournament->pools ?? 2)));

        foreach (self::snakePools($seeded->count(), $pools) as $index => $pool) {
            $entries = collect($pool)->map(fn (int $entry): TournamentParticipant => $seeded[$entry]);
            self::roundRobin($tournament, $division, $entries, 'pool', chr(65 + $index));
        }
    }

    /**
     * @param  Collection<int, TournamentParticipant>  $seeded
     */
    private static function roundRobin(
        Tournament $tournament,
        ?TournamentCategory $division,
        Collection $seeded,
        string $stage,
        ?string $pool,
    ): void {
        foreach (self::roundRobinPairs($seeded->count()) as $round => $pairs) {
            foreach ($pairs as $slot => [$first, $second]) {
                $match = self::create($tournament, $division, $stage, $pool, $round + 1, $slot + 1);
                $match->participant1_id = $seeded[$first]->id;
                $match->participant2_id = $seeded[$second]->id;
                self::fill($match);
            }
        }
    }

    private static function create(
        Tournament $tournament,
        ?TournamentCategory $division,
        string $stage,
        ?string $pool,
        int $round,
        int $slot,
        string $side = 'winners',
        ?string $name = null,
    ): TournamentMatch {
        return TournamentMatch::query()->create([
            'tournament_id' => $tournament->id,
            'tournament_category_id' => $division?->id,
            'stage' => $stage,
            'bracket_side' => $side,
            'round_name' => $name,
            'pool' => $pool,
            'round_number' => $round,
            'match_number' => $slot,
            'bye' => false,
            'status' => 'scheduled',
            'scheduled_at' => $tournament->starts_at,
        ]);
    }

    private static function fill(TournamentMatch $match): void
    {
        $hasBoth = $match->participant1_id !== null && $match->participant2_id !== null;

        if ($hasBoth) {
            if ($match->court_id === null) {
                $match->court_id = self::nextCourt($match);
            }

            // Both sides are known, so a slot that was waiting (or briefly
            // looked like a bye) is a real match now.
            $match->bye = false;

            if ($match->winner_id === null && $match->status !== 'bye') {
                $match->status = 'scheduled';
            }

            $match->save();
            self::ensureMatch($match);

            return;
        }

        $one = $match->participant1_id ?? $match->participant2_id;
        $openingRound = $match->stage === 'knockout' && (int) $match->round_number === 1
            && ($match->bracket_side ?? 'winners') === 'winners';

        // Only the opening knockout round can have a bye. A later slot with
        // one known side is simply waiting for its other feeder match.
        if ($openingRound && $one !== null && $match->winner_id === null) {
            $match->bye = true;
            $match->winner_id = $one;
            $match->status = 'bye';
            $match->save();
        }
    }

    private static function advance(TournamentMatch $match): void
    {
        if ($match->next_match_id === null || $match->winner_id === null) {
            return;
        }

        $next = TournamentMatch::query()->find($match->next_match_id);

        if ($next === null) {
            return;
        }

        if ($match->next_side === 0) {
            $next->participant1_id = $match->winner_id;
        } else {
            $next->participant2_id = $match->winner_id;
        }

        $next->save();
        self::fill($next);
    }

    /**
     * Creates the real match for a draw slot once both entries are known.
     * Tournament matches are ordinary matches (category "tournament").
     */
    public static function ensureMatch(TournamentMatch $slot): ?GameMatch
    {
        if ($slot->match_id !== null || $slot->winner_id !== null
            || $slot->participant1_id === null || $slot->participant2_id === null) {
            return null;
        }

        if (self::$drawing && self::$activeTournament !== null && (int) self::$activeTournament->id === (int) $slot->tournament_id) {
            $tournament = self::$activeTournament;
            $one = self::$activeParticipants[(int) $slot->participant1_id] ?? null;
            $two = self::$activeParticipants[(int) $slot->participant2_id] ?? null;
        } else {
            $tournament = Tournament::query()
                ->with(['participants.user', 'participants.partner'])
                ->find($slot->tournament_id);

            if ($tournament === null) {
                return null;
            }

            $one = $tournament->participants->firstWhere('id', $slot->participant1_id);
            $two = $tournament->participants->firstWhere('id', $slot->participant2_id);
        }

        if ($one === null || $two === null) {
            return null;
        }

        $division = self::divisionOf($slot, $tournament);
        $matchType = CompetitionView::matchType($division?->match_type ?? $tournament->match_type);
        $teamA = array_values(array_unique(array_filter([$one->user_id, $one->partner_id])));
        $teamB = array_values(array_unique(array_filter([$two->user_id, $two->partner_id])));
        $size = $matchType === 'singles' ? 1 : 2;

        if (count($teamA) !== $size || count($teamB) !== $size || array_intersect($teamA, $teamB) !== []) {
            return null;
        }

        $createGame = function () use ($slot, $teamA, $teamB, $tournament, $division, $matchType): GameMatch {
            $game = GameMatch::query()->create([
                'match_type' => $matchType,
                'category' => 'tournament',
                'format' => CompetitionView::game($division?->game ?? $tournament->game),
                'status' => 'scheduled',
                'venue_id' => $tournament->venue_id ?? $tournament->tenant_id,
                'court_id' => $slot->court_id,
                'tournament_id' => $tournament->id,
                'first_serving' => 0,
                'scorer_id' => app(UmpireAssignmentManager::class)->tournamentScorerId($tournament, $slot->court_id),
                'created_by' => $tournament->organizer_id,
                'score' => '',
            ]);

            foreach ([$teamA, $teamB] as $side => $players) {
                foreach ($players as $position => $playerId) {
                    MatchPlayer::query()->create([
                        'match_id' => $game->id,
                        'user_id' => $playerId,
                        'side' => $side,
                        'position' => $position,
                    ]);
                }
            }

            $slot->match_id = $game->id;
            $slot->save();

            return $game;
        };

        $game = (self::$drawing || DB::transactionLevel() > 0) ? $createGame() : DB::transaction($createGame);

        if (! self::$drawing && $tournament->status === 'in_progress') {
            $court = $slot->court_id === null ? null : Court::query()->find($slot->court_id);
            $pairing = CompetitionView::entryName($one).' vs '.CompetitionView::entryName($two)
                .($court === null ? '' : " on {$court->name}").'.';

            foreach (array_filter([$one->user_id, $one->partner_id, $two->user_id, $two->partner_id]) as $playerId) {
                NotificationService::send(
                    (int) $playerId,
                    'tournaments',
                    'tournament_match_ready',
                    "{$tournament->name}: your next match",
                    $pairing,
                    "/matches/{$game->id}",
                    about: array_filter([
                        'event_type' => 'tournament',
                        'event_id' => (string) $tournament->id,
                        'match_id' => (string) $game->id,
                        'court_id' => $court === null ? null : (string) $court->id,
                    ]),
                );
            }
        }

        return $game;
    }

    /**
     * After an official tournament match: move the winner on, finish a group,
     * or crown the champion.
     */
    public static function applyResult(GameMatch $game): void
    {
        $slot = TournamentMatch::query()->where('match_id', $game->id)->first();

        if ($slot === null) {
            return;
        }

        $tournament = Tournament::query()->find($slot->tournament_id);

        if ($tournament === null) {
            return;
        }

        $winnerId = (int) $game->winner_side === 0 ? $slot->participant1_id : $slot->participant2_id;

        if ($winnerId === null) {
            return;
        }

        self::recordWinner($slot, (int) $winnerId, (string) ($game->score ?? ''));
    }

    /**
     * Records a draw result and moves the bracket on. Kept separate from
     * applyResult for the older organizer score endpoint and for retries.
     */
    public static function recordWinner(TournamentMatch $slot, int $winnerId, string $score): void
    {
        if (! in_array($winnerId, [(int) $slot->participant1_id, (int) $slot->participant2_id], true)) {
            return;
        }

        if ($slot->winner_id !== null && (int) $slot->winner_id !== $winnerId) {
            return;
        }

        $tournament = Tournament::query()->find($slot->tournament_id);

        if ($tournament === null) {
            return;
        }

        $slot->winner_id = $winnerId;
        $slot->score = $score;
        $slot->status = 'completed';
        $slot->save();

        $division = self::divisionOf($slot, $tournament);

        if ($slot->stage === 'knockout' && self::isDoubleDraw($slot)) {
            self::advanceDouble($tournament, $division, $slot, $winnerId);
            app(UmpireAssignmentManager::class)->announceTournamentMatches($tournament);

            return;
        }

        if ($slot->stage === 'knockout') {
            $rounds = (int) self::slots((int) $tournament->id, $slot->tournament_category_id)
                ->where('stage', 'knockout')
                ->max('round_number');

            if ((int) $slot->round_number >= $rounds) {
                $loserId = (int) $slot->participant1_id === $winnerId
                    ? $slot->participant2_id
                    : $slot->participant1_id;

                $thirdPlaceId = null;

                if ($rounds >= 2) {
                    $thirdPlaceId = self::slots((int) $tournament->id, $slot->tournament_category_id)
                        ->where('stage', 'knockout')
                        ->where('round_number', $rounds - 1)
                        ->whereNotNull('winner_id')
                        ->get()
                        ->map(fn (TournamentMatch $m): ?int => (int) $m->winner_id === (int) $m->participant1_id
                            ? $m->participant2_id
                            : $m->participant1_id)
                        ->filter()
                        ->first();
                }

                self::finish($tournament, $division, $winnerId, $loserId, $thirdPlaceId);
            } else {
                self::advanceWinner($slot, $winnerId);
                app(UmpireAssignmentManager::class)->announceTournamentMatches($tournament);
            }

            return;
        }

        self::finishGroup($tournament, $division, (string) $slot->stage);
        app(UmpireAssignmentManager::class)->announceTournamentMatches($tournament);
    }

    /** Whether the match is part of a double elimination draw. */
    private static function isDoubleDraw(TournamentMatch $slot): bool
    {
        return self::slots((int) $slot->tournament_id, $slot->tournament_category_id)
            ->where('stage', 'knockout')
            ->where('bracket_side', 'grand_final')
            ->exists();
    }

    /** Move both teams on: the winner forward, the loser of a first loss to the losers bracket. */
    private static function advanceDouble(
        Tournament $tournament,
        ?TournamentCategory $division,
        TournamentMatch $slot,
        int $winnerId,
    ): void {
        $loserId = (int) $slot->participant1_id === $winnerId ? $slot->participant2_id : $slot->participant1_id;
        $loserId = $loserId === null ? null : (int) $loserId;

        if (! in_array($slot->bracket_side, ['grand_final', 'grand_final_reset'], true)) {
            self::advanceWinner($slot, $winnerId);

            if ($slot->loser_next_match_id !== null && $loserId !== null) {
                self::place((int) $slot->loser_next_match_id, (int) $slot->loser_next_side, $loserId);
            }

            self::settleMissingOpponents((int) $tournament->id, $slot->tournament_category_id);

            return;
        }

        $reset = $slot->bracket_side === 'grand_final_reset' ? null : self::slots((int) $tournament->id, $slot->tournament_category_id)
            ->where('bracket_side', 'grand_final_reset')
            ->whereNull('winner_id')
            ->first();

        // The first side comes unbeaten from the winners bracket.
        if ($reset !== null && $winnerId === (int) $slot->participant2_id) {
            $reset->participant1_id = $slot->participant1_id;
            $reset->participant2_id = $slot->participant2_id;
            $reset->save();
            self::fill($reset);

            return;
        }

        $reset?->update(['status' => 'cancelled', 'bye' => true]);

        $lastLosers = self::slots((int) $tournament->id, $slot->tournament_category_id)
            ->where('bracket_side', 'losers')
            ->orderByDesc('round_number')
            ->first();
        $third = $lastLosers?->winner_id === null
            ? null
            : ((int) $lastLosers->winner_id === (int) $lastLosers->participant1_id ? $lastLosers->participant2_id : $lastLosers->participant1_id);

        self::finish($tournament, $division, $winnerId, $loserId, $third === null ? null : (int) $third);
    }

    /**
     * A draw has its champion. A tournament with divisions ends when the last of
     * them does, and has a champion of its own only when there is just one.
     */
    private static function finish(
        Tournament $tournament,
        ?TournamentCategory $division,
        int $championId,
        ?int $runnerUpId,
        ?int $thirdPlaceId,
    ): void {
        $result = [
            'champion_participant_id' => $championId,
            'runner_up_participant_id' => $runnerUpId,
            'third_place_participant_id' => $thirdPlaceId,
            'status' => 'completed',
        ];

        if ($division === null) {
            $tournament->update($result);

            return;
        }

        $division->update($result);
        self::finishTournament($tournament);
    }

    /** End the tournament once every division that is played has a champion. */
    public static function finishTournament(Tournament $tournament): void
    {
        $played = $tournament->divisions()->where('status', '!=', 'cancelled')->get();

        if ($played->isEmpty() || $played->contains(fn (TournamentCategory $division): bool => $division->status !== 'completed')) {
            return;
        }

        $tournament->update([
            'status' => 'completed',
            ...($played->count() === 1 ? $played->first()->only([
                'champion_participant_id', 'runner_up_participant_id', 'third_place_participant_id',
            ]) : []),
        ]);
    }

    public static function replaceVoided(GameMatch $game): void
    {
        $slot = TournamentMatch::query()->where('match_id', $game->id)->first();

        if ($slot === null || $slot->winner_id !== null) {
            return;
        }

        $slot->match_id = null;
        $slot->score = null;
        $slot->status = 'scheduled';
        $slot->save();
        self::ensureMatch($slot);

        if ($slot->tournament !== null) {
            app(UmpireAssignmentManager::class)->announceTournamentMatches($slot->tournament);
        }
    }

    private static function advanceWinner(TournamentMatch $slot, int $winnerId): void
    {
        if ($slot->next_match_id !== null) {
            self::place((int) $slot->next_match_id, (int) $slot->next_side, $winnerId);
        }
    }

    private static function place(int $slotId, int $side, int $entryId): void
    {
        $next = TournamentMatch::query()->find($slotId);

        if ($next === null) {
            return;
        }

        if ($side === 0) {
            $next->participant1_id = $entryId;
        } else {
            $next->participant2_id = $entryId;
        }

        $next->save();
        self::fill($next);
    }

    private static function finishGroup(Tournament $tournament, ?TournamentCategory $division, string $stage): void
    {
        $slots = self::slots((int) $tournament->id, $division === null ? null : (int) $division->id)
            ->where('stage', $stage)
            ->get();

        if ($slots->isEmpty() || $slots->contains(fn (TournamentMatch $slot): bool => $slot->winner_id === null)) {
            return;
        }

        $tournament->load('matches');
        $tables = CompetitionView::standings($division === null ? $tournament : Divisions::scoped($tournament, $division));

        if ($stage === 'round_robin') {
            $rows = $tables[0]['rows'] ?? [];
            $champion = $rows[0]['entry']['id'] ?? null;
            $runnerUp = $rows[1]['entry']['id'] ?? null;
            $thirdPlace = $rows[2]['entry']['id'] ?? null;

            if ($champion !== null) {
                self::finish(
                    $tournament,
                    $division,
                    (int) $champion,
                    $runnerUp !== null ? (int) $runnerUp : null,
                    $thirdPlace !== null ? (int) $thirdPlace : null,
                );
            }

            return;
        }

        $alreadyDrawn = self::slots((int) $tournament->id, $division === null ? null : (int) $division->id)
            ->where('stage', 'knockout')
            ->exists();

        if ($alreadyDrawn) {
            return;
        }

        $ids = [];

        foreach ($tables as $table) {
            foreach (array_slice($table['rows'], 0, 2) as $row) {
                $ids[] = (int) $row['entry']['id'];
            }
        }

        if (count($ids) < 2) {
            return;
        }

        $entries = TournamentParticipant::query()
            ->with(['user', 'partner'])
            ->whereIn('id', $ids)
            ->get()
            ->keyBy('id');
        $seeded = collect($ids)
            ->map(fn (int $id): ?TournamentParticipant => $entries->get($id))
            ->filter()
            ->values();

        self::bracket($tournament, $division, $seeded);
    }

    /**
     * The court for a match whose teams are known. While a draw is made without
     * court rules the courts take turns. Otherwise it is the allowed court with
     * the fewest matches left to play.
     */
    public static function nextCourt(TournamentMatch $slot): ?int
    {
        $isDrawing = self::$drawing && self::$activeTournament !== null && self::$activeRules !== null;
        $tournament = $isDrawing ? self::$activeTournament : Tournament::query()->find($slot->tournament_id);

        if ($tournament === null) {
            return null;
        }

        $rules = $isDrawing ? self::$activeRules : CourtRules::of($tournament);
        $ids = $rules->courtIds();

        if ($isDrawing && $rules->isEmpty()) {
            return $ids === [] ? null : $ids[self::$courtCursor++ % count($ids)];
        }

        if (! $rules->isEmpty()) {
            $ids = $rules->courtsFor(self::divisionOf($slot, $tournament), self::stageOf($slot), (int) $slot->round_number);
        }

        if ($ids === []) {
            return null;
        }

        $load = $isDrawing ? self::$activeLoad : self::openMatches((int) $tournament->id, $slot->id === null ? null : (int) $slot->id);
        // The first of equals wins, so the organizer's order of courts decides.
        $court = array_reduce(
            $ids,
            fn (?int $best, int $id): int => $best === null || ($load[$id] ?? 0) < ($load[$best] ?? 0) ? $id : $best,
        );
        self::$activeLoad[$court] = (self::$activeLoad[$court] ?? 0) + 1;

        return $court;
    }

    /** The stage of a match, as the court rules name it. */
    public static function stageOf(TournamentMatch $slot): string
    {
        if ($slot->stage !== 'knockout') {
            return 'group';
        }

        $bracket = self::slots((int) $slot->tournament_id, $slot->tournament_category_id)
            ->where('stage', 'knockout')
            ->get(['id', 'bracket_side', 'round_number']);

        return CourtRules::stageOf(
            $slot,
            (int) $bracket->where('bracket_side', 'winners')->max('round_number'),
            $bracket->contains('bracket_side', 'grand_final'),
        );
    }

    /**
     * Matches still to play on each court.
     *
     * @return array<int, int>
     */
    private static function openMatches(int $tournamentId, ?int $exceptSlotId): array
    {
        return TournamentMatch::query()
            ->where('tournament_id', $tournamentId)
            ->whereNotNull('court_id')
            ->whereNotNull('participant1_id')
            ->whereNotNull('participant2_id')
            ->whereNull('winner_id')
            ->when($exceptSlotId !== null, fn (Builder $query) => $query->whereKeyNot($exceptSlotId))
            ->groupBy('court_id')
            ->selectRaw('court_id, count(*) as open_matches')
            ->pluck('open_matches', 'court_id')
            ->map(fn ($count): int => (int) $count)
            ->all();
    }

    private static function bracketSize(int $entries): int
    {
        return 2 ** max(1, (int) ceil(log(max($entries, 2), 2)));
    }

    /**
     * @return list<int>
     */
    private static function seedOrder(int $size): array
    {
        $order = [1];

        while (count($order) < $size) {
            $next = count($order) * 2;
            $expanded = [];

            foreach ($order as $seed) {
                $expanded[] = $seed;
                $expanded[] = $next + 1 - $seed;
            }

            $order = $expanded;
        }

        return $order;
    }

    /**
     * @return list<list<array{0: int, 1: int}>>
     */
    private static function roundRobinPairs(int $count): array
    {
        $ids = range(0, $count - 1);

        if ($count % 2 === 1) {
            $ids[] = -1;
        }

        $n = count($ids);
        $rounds = [];

        for ($round = 0; $round < $n - 1; $round++) {
            $pairs = [];

            for ($i = 0; $i < intdiv($n, 2); $i++) {
                $a = $ids[$i];
                $b = $ids[$n - 1 - $i];

                if ($a !== -1 && $b !== -1) {
                    $pairs[] = $a < $b ? [$a, $b] : [$b, $a];
                }
            }

            $rounds[] = $pairs;
            $last = array_pop($ids);
            array_splice($ids, 1, 0, [$last]);
        }

        return $rounds;
    }

    /**
     * @return list<list<int>>
     */
    private static function snakePools(int $count, int $pools): array
    {
        $out = array_fill(0, $pools, []);

        for ($i = 0; $i < $count; $i++) {
            $lap = intdiv($i, $pools);
            $position = $i % $pools;
            $out[$lap % 2 === 0 ? $position : $pools - 1 - $position][] = $i;
        }

        return $out;
    }
}
