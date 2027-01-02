<?php

namespace App\Support\Compat;

use App\Models\Club;
use App\Models\GameMatch;
use App\Models\GeoLocation;
use App\Models\MatchConfirmation;
use App\Models\MatchEvent;
use App\Models\MatchPlayer;
use App\Models\MatchRatingChange;
use App\Models\PlayerStatistic;
use App\Models\TournamentMatch;
use App\Models\User;
use App\Services\OpenPlay\MatchLifecycleManager;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Match lifecycle: immutable score events, result confirmation, ELO changes and
 * the tournament draw advancing when a result becomes official.
 */
class MatchEngine
{
    /** Why a rating history row was written. */
    public const REASON_RATED = 'rated';

    public const REASON_QUALIFYING = 'qualifying';

    public const REASON_VOIDED = 'voided';

    public const REASON_CORRECTED = 'corrected';

    /**
     * @param  array<string, mixed>  $data
     */
    public static function create(array $data, User $user): GameMatch
    {
        return DB::transaction(function () use ($data, $user): GameMatch {
            $match = GameMatch::query()->create([
                'match_type' => $data['match_type'],
                'category' => $data['category'],
                'format' => $data['format'],
                'status' => 'scheduled',
                'venue_id' => $data['venue_id'] ?? null,
                'court_id' => $data['court_id'] ?? null,
                'session_id' => $data['session_id'] ?? null,
                'tournament_id' => null,
                'first_serving' => (int) ($data['first_serving'] ?? 0),
                'scorer_id' => (int) ($data['scorer_id'] ?? $user->id),
                'created_by' => (int) $user->id,
                'score' => '',
            ]);

            foreach ([0, 1] as $side) {
                foreach (array_values($data['team_'.$side] ?? []) as $position => $playerId) {
                    MatchPlayer::query()->create([
                        'match_id' => $match->id,
                        'user_id' => (int) $playerId,
                        'side' => $side,
                        'position' => $position,
                    ]);
                }
            }

            return $match;
        });
    }

    /**
     * The cap and the time limit are only there when the match has one.
     *
     * @return array{target: int, win_by: int, best_of: int, scoring: string, cap?: int, time_limit_minutes?: int}
     */
    public static function format(GameMatch $match): array
    {
        $stored = is_array($match->format) ? $match->format : [];
        $target = (int) ($stored['target'] ?? 11);
        $winBy = (int) ($stored['win_by'] ?? 2);
        $bestOf = (int) ($stored['best_of'] ?? 1);
        $target = in_array($target, [11, 15, 21], true) ? $target : 11;
        $cap = (int) ($stored['cap'] ?? 0);

        return [
            'target' => $target,
            'win_by' => in_array($winBy, [1, 2], true) ? $winBy : 2,
            'best_of' => in_array($bestOf, [1, 3], true) ? $bestOf : 1,
            'scoring' => ($stored['scoring'] ?? 'side_out') === 'rally' ? 'rally' : 'side_out',
        ] + array_filter([
            'cap' => $cap >= $target ? $cap : 0,
            'time_limit_minutes' => (int) ($stored['time_limit_minutes'] ?? 0),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function state(GameMatch $match): array
    {
        $match->loadMissing('events');

        return MatchScoring::replay(
            self::inputs($match),
            self::format($match),
            (string) $match->match_type,
            (int) $match->first_serving,
        );
    }

    /**
     * @return list<array{type: string, winner: int|null}>
     */
    public static function inputs(GameMatch $match): array
    {
        return $match->events
            ->map(fn (MatchEvent $event): array => [
                'type' => (string) $event->type,
                'winner' => $event->winner === null ? null : (int) $event->winner,
            ])
            ->values()
            ->all();
    }

    public static function scoreText(GameMatch $match): string
    {
        $state = self::state($match);

        return $state['rallies'] > 0 ? MatchScoring::finalScore($state) : '';
    }

    public static function recordEvent(
        GameMatch $match,
        string $uuid,
        string $type,
        ?int $winner,
        int $scorerId,
    ): MatchEvent {
        return DB::transaction(function () use ($match, $uuid, $type, $winner, $scorerId): MatchEvent {
            $event = MatchEvent::query()->create([
                'match_id' => $match->id,
                'seq' => ((int) MatchEvent::query()->where('match_id', $match->id)->max('seq')) + 1,
                'event_uuid' => $uuid,
                'type' => $type,
                'winner' => $winner,
                'scorer_id' => $scorerId,
            ]);

            $match->load('events');
            $state = self::state($match);
            $match->score = $state['rallies'] > 0 ? MatchScoring::finalScore($state) : '';
            $match->winner_side = $state['winner'];
            $match->save();

            return $event;
        });
    }

    public static function submit(GameMatch $match, int $userId): bool
    {
        $state = self::state($match);

        if ($match->status !== 'in_progress' || $state['winner'] === null) {
            return false;
        }

        $match->submitted_by = $userId;
        $match->submitted_at = now();
        $match->ended_at = now();
        $match->score = MatchScoring::finalScore($state);
        $match->winner_side = $state['winner'];

        $onTeam = $match->players()->where('user_id', $userId)->exists();

        if ($match->category === 'casual' || ! $onTeam) {
            $match->save();

            return self::complete($match, $userId);
        }

        $match->status = 'awaiting_confirmation';
        $match->save();

        $match->loadMissing('players.user');
        $side = MatchView::awaitingSide($match);
        $submitter = User::query()->find($userId);
        $name = NotificationService::firstName((string) ($submitter?->name ?? 'A player'));
        $score = (string) ($match->score ?: self::scoreText($match));

        if ($side !== null) {
            foreach ($match->players->where('side', $side) as $player) {
                NotificationService::send(
                    (int) $player->user_id,
                    'matches',
                    'result_to_confirm',
                    'Confirm your result',
                    "{$name} submitted {$score}. Confirm it, or dispute it if it's wrong. It's official in 48 hours otherwise.",
                    $match->publicPath(),
                );
            }
        }

        return true;
    }

    public static function complete(GameMatch $match, ?int $by, bool $notify = true): bool
    {
        $completed = DB::transaction(function () use ($match, $by): bool {
            $row = GameMatch::query()
                ->with(['players.user', 'events'])
                ->lockForUpdate()
                ->find($match->id);

            if ($row === null || in_array($row->status, ['completed', 'voided'], true)) {
                return false;
            }

            $state = self::state($row);

            if ($state['winner'] === null) {
                return false;
            }

            $row->status = 'completed';
            $row->score = MatchScoring::finalScore($state);
            $row->winner_side = $state['winner'];
            $row->ended_at ??= now();
            $row->verified_at = now();
            $row->verified_by = $by;
            $row->save();

            if ($row->category !== 'casual') {
                self::applyRatings($row);
            }

            self::applyTotals($row);

            if ($row->tournament_id !== null) {
                TournamentDraw::applyResult($row);
            }

            return true;
        });

        $match->refresh();

        if ($completed) {
            self::syncOpenPlayMatch($match, $by);
        }

        if ($completed && $notify) {
            self::notifyOfficial($match);
        }

        return $completed;
    }

    /**
     * Finish a match with a winner chosen by the scorer. Used when the match
     * ends early or the scorer decides the winner by hand.
     */
    public static function completeWithWinner(
        GameMatch $match,
        ?int $by,
        int $winnerSide,
        ?string $score = null,
    ): bool {
        if (! in_array($winnerSide, [0, 1], true)) {
            return false;
        }

        $completed = DB::transaction(function () use ($match, $by, $winnerSide, $score): bool {
            $row = GameMatch::query()
                ->with(['players.user', 'events'])
                ->lockForUpdate()
                ->find($match->id);

            if ($row === null || in_array($row->status, ['completed', 'voided'], true)) {
                return false;
            }

            $scoreText = $score !== null && trim($score) !== ''
                ? trim($score)
                : (self::scoreText($row) !== '' ? self::scoreText($row) : (string) ($row->score ?? ''));

            $row->status = 'completed';
            $row->score = $scoreText;
            $row->winner_side = $winnerSide;
            $row->submitted_by = $by;
            $row->submitted_at = now();
            $row->ended_at ??= now();
            $row->verified_at = now();
            $row->verified_by = $by;
            $row->save();

            if ($row->category !== 'casual') {
                self::applyRatings($row);
            }

            self::applyTotals($row);

            if ($row->tournament_id !== null) {
                TournamentDraw::applyResult($row);
            }

            return true;
        });

        $match->refresh();

        if ($completed) {
            self::syncOpenPlayMatch($match, $by);
            self::notifyOfficial($match);
        }

        return $completed;
    }

    /**
     * Stage a submitted Live Scorer match onto its Open Play match as `awaiting_confirmation`
     * so the host reviews the submitted score on the Run Console and clicks "Record Result".
     */
    private static function syncOpenPlayMatch(GameMatch $match, ?int $actorId): void
    {
        app(MatchLifecycleManager::class)->syncCompletedGameMatch($match, $actorId);
    }

    /**
     * Close a live open play match with the result its host recorded. When the
     * scorer had submitted another winner, the players' totals move with it.
     *
     * In a ranked session the host's result is the confirmed one, so it is the
     * moment the match is rated. A later change of winner corrects the rating
     * history instead of editing it.
     */
    public static function applyHostResult(
        GameMatch $match,
        int $by,
        int $winnerSide,
        ?string $score,
        bool $ranked = false,
    ): void {
        $rated = DB::transaction(function () use ($match, $by, $winnerSide, $score, $ranked): bool {
            $row = GameMatch::query()
                ->with(['players.user', 'events'])
                ->lockForUpdate()
                ->find($match->id);

            if ($row === null || $row->status === 'voided') {
                return false;
            }

            // Only a ranked open play result is rated here. Other rated matches
            // are corrected through their own screens.
            if ($row->category !== 'casual') {
                if ($row->status === 'completed' && self::currentRatingChanges($row)->isNotEmpty()) {
                    if ((int) $row->winner_side !== $winnerSide) {
                        self::correctRatings($row, $winnerSide);
                    }

                    $row->score = $score ?? (string) ($row->score ?? '');
                    $row->save();
                }

                return false;
            }

            $wasCompleted = $row->status === 'completed';
            $previousWinner = $row->winner_side === null ? null : (int) $row->winner_side;

            $row->status = 'completed';
            $row->winner_side = $winnerSide;
            $row->score = $score ?? (string) ($row->score ?? '');
            $row->ended_at ??= now();
            $row->verified_at = now();
            $row->verified_by = $by;
            $row->save();

            if (! $wasCompleted) {
                self::applyTotals($row);
            } elseif ($previousWinner !== $winnerSide) {
                self::swapTotals($row);
            }

            if (! $ranked) {
                return false;
            }

            $row->category = 'competitive';
            $row->save();
            self::applyRatings($row);

            return true;
        });

        if ($rated) {
            self::notifyOfficial($match->refresh());
        }
    }

    /** Move a counted win from one side to the other after a changed result. */
    private static function swapTotals(GameMatch $match): void
    {
        foreach ($match->players as $player) {
            $won = (int) $player->side === (int) $match->winner_side;
            $stat = self::statFor((int) $player->user_id);
            $stat->matches_won = max(0, (int) $stat->matches_won + ($won ? 1 : -1));
            $stat->matches_lost = max(0, (int) $stat->matches_lost + ($won ? -1 : 1));
            $stat->save();
        }
    }

    private static function notifyOfficial(GameMatch $match): void
    {
        if ($match->category === 'casual') {
            return;
        }

        $match->loadMissing(['players.user', 'ratingChanges']);
        $score = (string) ($match->score ?? '');
        $base = $score === '' ? '' : $score.'.';

        foreach ($match->players as $player) {
            $change = $match->ratingChanges->first(
                fn (MatchRatingChange $row): bool => (int) $row->player_id === (int) $player->user_id
                    && $row->kind === 'match',
            );
            $won = (int) $player->side === (int) $match->winner_side;
            $body = $base;

            if ($change !== null) {
                $body .= ' Your '.$match->match_type.' rating '
                    .((int) $change->change >= 0 ? 'rose ' : 'fell ')
                    .abs((int) $change->change).' to '.(int) $change->new_rating.'.';
            }

            NotificationService::send(
                (int) $player->user_id,
                'matches',
                'result_official',
                $won ? "You won: it's official" : 'Result is official',
                trim($body),
                $match->publicPath(),
            );
        }
    }

    /**
     * Undo a completed, non-tournament result with compensating ledger entries.
     */
    public static function reverse(GameMatch $match, int $by, string $reason): int
    {
        return DB::transaction(function () use ($match, $reason): int {
            $row = GameMatch::query()
                ->with(['players'])
                ->lockForUpdate()
                ->find($match->id);

            if ($row === null || $row->status !== 'completed') {
                return 0;
            }

            $original = self::currentRatingChanges($row);

            foreach ($original as $change) {
                self::postRatingChange(
                    $row,
                    (int) $change->player_id,
                    (string) $change->type,
                    kind: 'reversal',
                    revision: (int) $change->revision,
                    change: -(int) $change->change,
                    won: self::wasWin($row, $change),
                    eligible: $change->eligible ?? true,
                    reason: self::REASON_VOIDED,
                    reversalOf: (int) $change->id,
                    games: -1,
                );
            }

            $winner = (int) ($row->winner_side ?? 0);

            // A casual result was never in the format's rated games, so only
            // the overall totals come back out.
            foreach ($row->players as $player) {
                $stat = self::statFor((int) $player->user_id);
                $stat->matches_played = max(0, (int) $stat->matches_played - 1);

                if ((int) $player->side === $winner) {
                    $stat->matches_won = max(0, (int) $stat->matches_won - 1);
                } else {
                    $stat->matches_lost = max(0, (int) $stat->matches_lost - 1);
                }

                $stat->save();
            }

            $row->status = 'voided';
            $row->void_reason = $reason;
            $row->ended_at ??= now();
            $row->save();

            return $original->count();
        });
    }

    public static function settleDue(): void
    {
        $due = GameMatch::query()
            ->where('status', 'awaiting_confirmation')
            ->whereNotNull('submitted_at')
            ->where('submitted_at', '<=', now()->subHours(48))
            ->orderBy('id')
            ->get();

        foreach ($due as $match) {
            self::complete($match, null);
        }
    }

    public static function canManage(GameMatch $match, ?int $viewerId): bool
    {
        if ($viewerId === null) {
            return false;
        }

        $user = User::query()->find($viewerId);

        if ($user === null) {
            return false;
        }

        if ((int) $match->created_by === $viewerId) {
            return true;
        }

        if ($match->tournament !== null && CompetitionView::canManage($match->tournament, $viewerId)) {
            return true;
        }

        if ($match->session !== null && Contract::canManageOpenPlay($match->session, $viewerId)) {
            return true;
        }

        // A tournament or session match belongs to its organizer. Hosting it on
        // a venue's court doesn't let the venue's staff score or change it.
        if ($match->tournament_id !== null || $match->session_id !== null) {
            return false;
        }

        return $match->venue_id !== null && CompetitionView::canManageVenue((int) $match->venue_id, $viewerId);
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function stats(int $userId, int $viewerId): ?array
    {
        $user = User::query()->with('playerProfile')->find($userId);

        if ($user === null || $user->account_status === 'deleted') {
            return null;
        }

        $profile = $user->playerProfile;
        $chain = $profile === null ? null : GeoLocation::chain($profile->barangay_id);
        $isOrganizer = $user->isOrganizer();
        $rules = RatingRules::current();

        // When the target user is a club organizer viewed by another member,
        // avoid creating PlayerStatistic rows or exposing player-only metrics.
        if ($isOrganizer && $userId !== $viewerId) {
            $organizerClubs = Club::query()
                ->where('creator_id', $userId)
                ->where('status', 'active')
                ->orderBy('name')
                ->get()
                ->filter(fn (Club $club): bool => CommunityView::isActiveCommunityMember($club, $viewerId)
                    || CommunityView::canManageCommunity($club, $viewerId))
                ->map(fn (Club $club): array => [
                    'id' => (string) $club->id,
                    'name' => (string) $club->name,
                    'slug' => (string) $club->slug,
                    'city' => $club->city ?: null,
                    'contact_email' => $club->contact_email ?: null,
                    'contact_phone' => $club->contact_phone ?: null,
                ])
                ->values()
                ->all();

            $emptyRating = fn (string $type): array => [
                'type' => $type,
                'rating' => (int) $rules['initial'],
                'provisional' => true,
                'status' => 'unranked',
                'games' => 0,
                'wins' => 0,
                'losses' => 0,
                'matches_to_rank' => (int) $rules['minimum_matches'],
                'minimum_matches' => (int) $rules['minimum_matches'],
            ];

            return [
                'player' => [
                    'id' => (string) $userId,
                    'public_path' => $user->publicPath(),
                    'name' => (string) ($profile?->display_name ?: $user->name),
                    'home_city' => $chain === null ? null : $chain['city']->name,
                    'skill' => '',
                    'avatar_url' => Contract::avatarUrl($user->avatar),
                    'avatar_style' => Contract::avatarStyle($user),
                    'avatar_frame' => $profile?->avatar_frame,
                    'is_organizer' => true,
                ],
                'ratings' => [
                    'singles' => $emptyRating('singles'),
                    'doubles' => $emptyRating('doubles'),
                ],
                'totals' => [
                    'played' => 0,
                    'wins' => 0,
                    'losses' => 0,
                    'casual' => 0,
                ],
                'form' => [],
                'history' => [
                    'singles' => [],
                    'doubles' => [],
                ],
                'recent' => [],
                'ranks' => [],
                'organizer_clubs' => $organizerClubs,
            ];
        }

        $stat = PlayerStatistic::query()->firstOrCreate(
            ['user_id' => $userId],
            [
                'current_rating' => $rules['initial'],
                'singles_rating' => $rules['initial'],
                'doubles_rating' => $rules['initial'],
            ],
        );

        $finished = GameMatch::query()
            ->with(['players.user', 'venue', 'court', 'session', 'scorer', 'creator'])
            ->where('status', 'completed')
            ->whereHas('players', fn ($query) => $query->where('user_id', $userId))
            ->orderBy('ended_at')
            ->orderBy('id')
            ->get();

        $won = fn (GameMatch $match): bool => $match->winner_side !== null
            && $match->players
                ->where('side', (int) $match->winner_side)
                ->contains(fn (MatchPlayer $player): bool => (int) $player->user_id === $userId);
        $ratingSummary = function (string $type) use ($stat, $rules): array {
            $games = (int) $stat->{$type.'_matches'};
            $rating = (int) round((float) ($stat->{$type.'_rating'} ?? $stat->current_rating ?? $rules['initial']));

            $status = RatingRules::status($games, $rules);

            return [
                'type' => $type,
                'rating' => $rating,
                'provisional' => $status !== 'ranked',
                'status' => $status,
                'games' => $games,
                'wins' => (int) $stat->{$type.'_wins'},
                'losses' => (int) $stat->{$type.'_losses'},
                'matches_to_rank' => max($rules['minimum_matches'] - $games, 0),
                'minimum_matches' => (int) $rules['minimum_matches'],
            ];
        };
        $history = function (string $type) use ($userId): array {
            return MatchRatingChange::query()
                ->where('player_id', $userId)
                ->where('type', $type)
                ->whereIn('kind', ['match', 'reversal'])
                ->orderBy('created_at')
                ->orderBy('id')
                ->get()
                ->map(fn (MatchRatingChange $row): array => [
                    'at' => $row->created_at->toIso8601String(),
                    'rating' => (int) $row->new_rating,
                    'match_id' => (string) $row->match_id,
                    'change' => (int) $row->change,
                    'kind' => (string) $row->kind,
                    'result' => $row->result,
                    'reason' => $row->reason,
                ])
                ->all();
        };
        $ranks = [];

        foreach (['singles', 'doubles'] as $type) {
            foreach (CompetitionView::homeAreas($userId) as $area) {
                $board = CompetitionView::leaderboard($type, $area['scope'], $area['id'], $viewerId);
                $row = collect($board['ranked'])->firstWhere('player.id', (string) $userId);

                if ($row !== null) {
                    $ranks[] = [
                        'type' => $type,
                        'area' => $area,
                        'rank' => (int) $row['rank'],
                        'of' => count($board['ranked']),
                    ];
                }
            }
        }

        return [
            'player' => [
                'id' => (string) $userId,
                'public_path' => $user->publicPath(),
                'name' => (string) ($profile?->display_name ?: $user->name),
                'home_city' => $chain === null ? null : $chain['city']->name,
                'skill' => (string) ($profile?->skill_level ?: 'intermediate'),
                'avatar_url' => Contract::avatarUrl($user->avatar),
                'avatar_style' => Contract::avatarStyle($user),
                'avatar_frame' => $profile?->avatar_frame,
                'is_organizer' => $user->isOrganizer(),
            ],
            'ratings' => [
                'singles' => $ratingSummary('singles'),
                'doubles' => $ratingSummary('doubles'),
            ],
            'totals' => [
                'played' => (int) $stat->matches_played,
                'wins' => (int) $stat->matches_won,
                'losses' => (int) $stat->matches_lost,
                'casual' => $finished->where('category', 'casual')->count(),
            ],
            'form' => $finished->slice(-5)->map(fn (GameMatch $match): string => $won($match) ? 'W' : 'L')->values()->all(),
            'history' => [
                'singles' => $history('singles'),
                'doubles' => $history('doubles'),
            ],
            'recent' => $finished->reverse()->take(10)->map(fn (GameMatch $match): array => MatchView::summary($match))->values()->all(),
            'ranks' => $ranks,
        ];
    }

    /**
     * Rate a newly official match once. A player's rating moves from their
     * `minimum_matches`-th rated match of the format on. Before that the match
     * still counts, with a change of 0, so the next one can rank them.
     */
    private static function applyRatings(GameMatch $match): void
    {
        if (MatchRatingChange::query()->where('match_id', $match->id)->where('kind', 'match')->exists()) {
            return;
        }

        $type = (string) $match->match_type;

        if (! in_array($type, ['singles', 'doubles'], true)) {
            return;
        }

        $rules = RatingRules::current();
        $teams = [[], []];
        $gamesBefore = [];

        foreach ($match->players as $player) {
            $stat = self::statFor((int) $player->user_id);
            $gamesBefore[(int) $player->user_id] = (int) $stat->{$type.'_matches'};
            $teams[(int) $player->side][] = [
                'id' => (int) $player->user_id,
                'rating' => self::ratingOf($stat, $type),
                'games' => (int) $stat->{$type.'_matches'},
            ];
        }

        foreach (MatchScoring::ratingChanges($teams, (int) $match->winner_side, $rules) as $change) {
            $eligible = RatingRules::movesRating($gamesBefore[$change['id']], $rules);

            self::postRatingChange(
                $match,
                $change['id'],
                $type,
                kind: 'match',
                revision: 0,
                change: $eligible ? $change['change'] : 0,
                won: self::sideOf($match, $change['id']) === (int) $match->winner_side,
                eligible: $eligible,
                reason: $eligible ? self::REASON_RATED : self::REASON_QUALIFYING,
                reversalOf: null,
                games: 1,
            );
        }
    }

    /**
     * Replace a rated result's winner: undo the current changes, then rate the
     * match again from the ratings the players had before it. Matches played
     * since keep their own changes.
     */
    private static function correctRatings(GameMatch $match, int $winnerSide): void
    {
        $current = self::currentRatingChanges($match);
        $firstRating = MatchRatingChange::query()
            ->where('match_id', $match->id)
            ->where('kind', 'match')
            ->where('revision', 0)
            ->get()
            ->keyBy('player_id');
        $revision = (int) $current->max('revision');
        $type = (string) $match->match_type;

        foreach ($current as $change) {
            self::postRatingChange(
                $match,
                (int) $change->player_id,
                (string) $change->type,
                kind: 'reversal',
                revision: $revision,
                change: -(int) $change->change,
                won: self::wasWin($match, $change),
                eligible: $change->eligible ?? true,
                reason: self::REASON_CORRECTED,
                reversalOf: (int) $change->id,
                games: -1,
            );
        }

        $match->winner_side = $winnerSide;
        $match->save();
        self::swapTotals($match);

        $rules = RatingRules::current();
        $teams = [[], []];

        foreach ($match->players as $player) {
            $first = $firstRating->get($player->user_id);

            if ($first === null) {
                continue;
            }

            $teams[(int) $player->side][] = [
                'id' => (int) $player->user_id,
                'rating' => (int) $first->old_rating,
                'games' => self::ratedMatchesBefore($first),
            ];
        }

        foreach (MatchScoring::ratingChanges($teams, $winnerSide, $rules) as $change) {
            $eligible = (bool) ($firstRating->get($change['id'])?->eligible ?? true);

            self::postRatingChange(
                $match,
                $change['id'],
                $type,
                kind: 'match',
                revision: $revision + 1,
                change: $eligible ? $change['change'] : 0,
                won: self::sideOf($match, $change['id']) === $winnerSide,
                eligible: $eligible,
                reason: self::REASON_CORRECTED,
                reversalOf: null,
                games: 1,
            );
        }
    }

    /**
     * Write one history row and move the player's rating and format record
     * with it. `$games` is 1 when the match is added and -1 when it is undone.
     */
    private static function postRatingChange(
        GameMatch $match,
        int $playerId,
        string $type,
        string $kind,
        int $revision,
        int $change,
        bool $won,
        bool $eligible,
        string $reason,
        ?int $reversalOf,
        int $games,
    ): void {
        $type = $type === 'singles' ? 'singles' : 'doubles';
        $stat = self::statFor($playerId);
        $current = self::ratingOf($stat, $type);
        $new = $current + $change;

        MatchRatingChange::query()->create([
            'match_id' => $match->id,
            'player_id' => $playerId,
            'type' => $type,
            'kind' => $kind,
            'revision' => $revision,
            'old_rating' => $current,
            'change' => $change,
            'new_rating' => $new,
            'result' => $won ? 'win' : 'loss',
            'eligible' => $eligible,
            'reason' => $reason,
            'reversal_of_id' => $reversalOf,
            'version' => $kind === 'reversal' ? MatchScoring::RATING_VERSION.'-reversal' : MatchScoring::RATING_VERSION,
        ]);

        $stat->{$type.'_rating'} = $new;
        $stat->current_rating = $new;
        $stat->{$type.'_matches'} = max(0, (int) $stat->{$type.'_matches'} + $games);
        $record = $type.($won ? '_wins' : '_losses');
        $stat->{$record} = max(0, (int) $stat->{$record} + $games);
        $stat->save();
    }

    /**
     * The changes that currently count for a match: its latest revision.
     *
     * @return EloquentCollection<int, MatchRatingChange>
     */
    private static function currentRatingChanges(GameMatch $match): EloquentCollection
    {
        $revision = MatchRatingChange::query()
            ->where('match_id', $match->id)
            ->where('kind', 'match')
            ->max('revision');

        if ($revision === null) {
            return new EloquentCollection;
        }

        return MatchRatingChange::query()
            ->where('match_id', $match->id)
            ->where('kind', 'match')
            ->where('revision', (int) $revision)
            ->orderBy('id')
            ->get();
    }

    /** Rated matches of the format the player had finished before this one. */
    private static function ratedMatchesBefore(MatchRatingChange $change): int
    {
        return MatchRatingChange::query()
            ->where('player_id', $change->player_id)
            ->where('type', $change->type)
            ->where('kind', 'match')
            ->where('revision', 0)
            ->where('id', '<', $change->id)
            ->whereHas('match', fn ($query) => $query->where('status', 'completed'))
            ->count();
    }

    private static function wasWin(GameMatch $match, MatchRatingChange $change): bool
    {
        if ($change->result !== null) {
            return $change->result === 'win';
        }

        return self::sideOf($match, (int) $change->player_id) === (int) $match->winner_side;
    }

    private static function sideOf(GameMatch $match, int $playerId): ?int
    {
        $player = $match->players->firstWhere('user_id', $playerId);

        return $player === null ? null : (int) $player->side;
    }

    private static function ratingOf(PlayerStatistic $stat, string $type): int
    {
        return (int) round((float) ($stat->{$type.'_rating'} ?? $stat->current_rating ?? RatingRules::current()['initial']));
    }

    private static function applyTotals(GameMatch $match): void
    {
        foreach ($match->players as $player) {
            $stat = self::statFor((int) $player->user_id);
            $stat->matches_played = (int) $stat->matches_played + 1;

            if ((int) $player->side === (int) $match->winner_side) {
                $stat->matches_won = (int) $stat->matches_won + 1;
            } else {
                $stat->matches_lost = (int) $stat->matches_lost + 1;
            }

            $stat->save();
        }
    }

    private static function statFor(int $userId): PlayerStatistic
    {
        $initial = RatingRules::current()['initial'];

        return PlayerStatistic::query()->firstOrCreate(
            ['user_id' => $userId],
            [
                'current_rating' => $initial,
                'singles_rating' => $initial,
                'doubles_rating' => $initial,
            ],
        );
    }

    public static function uuid(): string
    {
        return (string) Str::uuid();
    }

    public static function pendingTournamentSlot(GameMatch $match): ?TournamentMatch
    {
        return TournamentMatch::query()->where('match_id', $match->id)->first();
    }

    public static function confirm(GameMatch $match, int $userId): bool
    {
        $side = MatchView::awaitingSide($match);

        if ($match->status !== 'awaiting_confirmation' || $side === null) {
            return false;
        }

        $onSide = $match->players
            ->where('side', $side)
            ->contains(fn (MatchPlayer $player): bool => (int) $player->user_id === $userId);

        if (! $onSide) {
            return false;
        }

        MatchConfirmation::query()->firstOrCreate(
            ['match_id' => $match->id, 'player_id' => $userId],
            ['confirmed_at' => now()],
        );

        return self::complete($match, $userId);
    }
}
