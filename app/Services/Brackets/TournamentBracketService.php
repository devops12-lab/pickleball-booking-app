<?php

namespace App\Services\Brackets;

use App\Models\Court;
use App\Models\GameMatch;
use App\Models\MatchResultAudit;
use App\Models\Tournament;
use App\Models\TournamentCategory;
use App\Models\TournamentMatch;
use App\Models\TournamentParticipant;
use App\Models\User;
use App\Services\Sync\SyncChangeTracker;
use App\Support\Compat\CompetitionView;
use App\Support\Compat\MatchEngine;
use App\Support\Compat\TournamentDraw;
use App\Support\EventPlace;
use App\Support\PublicPlayer;
use App\Support\Tournaments\Divisions;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

class TournamentBracketService
{
    public const array FORMATS = [
        'single_elimination',
        'double_elimination',
        'round_robin',
        'pool_play',
        'pool_knockout',
        'pool_double_elimination',
    ];

    public const array MATCH_STATUSES = [
        'pending',
        'scheduled',
        'ready',
        'in_progress',
        'completed',
        'awaiting_verification',
        'disputed',
        'cancelled',
        'walkover',
    ];

    public function __construct(
        private readonly SyncChangeTracker $tracker,
    ) {}

    public function canManage(User $user, Tournament $tournament): bool
    {
        if ($user->hasRole('admin') || $user->hasRole('sysadmin')) {
            return true;
        }

        return CompetitionView::canManage($tournament, (int) $user->id);
    }

    /**
     * Generate (or safely regenerate before play starts) the tournament bracket.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function generate(Tournament $tournament, User $actor, array $options = []): array
    {
        if (! $this->canManage($actor, $tournament)) {
            throw new AccessDeniedHttpException("You don't have permission to make the draw for this tournament.");
        }

        if (Divisions::has($tournament)) {
            throw new ConflictHttpException('This tournament has divisions, each with its own draw. Start it from the tournament page.');
        }

        return DB::transaction(function () use ($tournament, $actor, $options): array {
            $lockedTournament = Tournament::query()->lockForUpdate()->findOrFail($tournament->id);

            $existingMatches = TournamentMatch::query()
                ->where('tournament_id', $lockedTournament->id)
                ->get();

            if ($existingMatches->isNotEmpty()) {
                $hasStarted = $existingMatches->contains(
                    fn (TournamentMatch $m): bool => in_array($m->status, ['in_progress', 'completed', 'walkover', 'disputed'], true)
                ) || GameMatch::query()
                    ->where('tournament_id', $lockedTournament->id)
                    ->whereNotIn('status', ['scheduled', 'voided'])
                    ->exists();

                if ($hasStarted) {
                    throw new ConflictHttpException("Matches have already started, so the draw can't be made again.");
                }

                if (! (bool) ($options['confirm_regenerate'] ?? false)) {
                    throw new ConflictHttpException('This tournament already has a draw. Confirm that you want to replace it.');
                }

                GameMatch::query()->where('tournament_id', $lockedTournament->id)->delete();
                TournamentMatch::query()->where('tournament_id', $lockedTournament->id)->delete();
            }

            if (isset($options['format']) && in_array($options['format'], self::FORMATS, true)) {
                $lockedTournament->format = (string) $options['format'];
            }
            if (isset($options['seeding_mode']) && in_array($options['seeding_mode'], ['rating', 'manual', 'random'], true)) {
                $lockedTournament->seeding_mode = (string) $options['seeding_mode'];
            }
            if (isset($options['pools']) && is_numeric($options['pools'])) {
                $lockedTournament->pools = max(2, min(4, (int) $options['pools']));
            }

            $entries = TournamentParticipant::query()
                ->with(['user:id,name', 'partner:id,name'])
                ->where('tournament_id', $lockedTournament->id)
                ->whereNotIn('status', ['pending_payment', 'withdrawn', 'cancelled'])
                ->get();

            // Prevent duplicate user entries
            $uniqueEntries = $entries->unique('id')->values();
            $format = in_array($lockedTournament->format, self::FORMATS, true)
                ? $lockedTournament->format
                : 'single_elimination';

            $minRequired = match ($format) {
                'round_robin' => 3,
                'pool_play', 'pool_knockout', 'pool_double_elimination' => max(4, ((int) ($lockedTournament->pools ?? 2)) * 2),
                default => 2,
            };

            if ($uniqueEntries->count() < $minRequired) {
                throw new UnprocessableEntityHttpException("This format needs at least {$minRequired} confirmed entries.");
            }

            $seeded = $this->applySeeding($uniqueEntries, (string) ($lockedTournament->seeding_mode ?? 'rating'), $options['manual_seeds'] ?? null);

            $courtIds = $this->resolveCourtIds($lockedTournament);
            $startsAt = $lockedTournament->starts_at ?? now()->addHour();

            match ($format) {
                'single_elimination' => $this->buildSingleElimination($lockedTournament, $seeded, $courtIds, $startsAt),
                'double_elimination' => $this->buildDoubleElimination($lockedTournament, $seeded, $courtIds, $startsAt),
                'round_robin' => $this->buildRoundRobin($lockedTournament, $seeded, $courtIds, $startsAt, 'round_robin', null),
                'pool_play', 'pool_knockout', 'pool_double_elimination' => $this->buildPools($lockedTournament, $seeded, $courtIds, $startsAt),
            };

            $this->settleMissingOpponents((int) $lockedTournament->id);

            $lockedTournament->status = 'in_progress';
            $lockedTournament->champion_participant_id = null;
            $lockedTournament->runner_up_participant_id = null;
            $lockedTournament->third_place_participant_id = null;
            $lockedTournament->version = ((int) ($lockedTournament->getAttributes()['version'] ?? 1)) + 1;
            $lockedTournament->save();

            MatchResultAudit::query()->create([
                'entity_type' => 'tournament',
                'entity_id' => $lockedTournament->id,
                'actor_id' => $actor->id,
                'action' => 'bracket_generated',
                'new_state' => [
                    'format' => $format,
                    'seeding_mode' => $lockedTournament->seeding_mode,
                    'participants' => $seeded->count(),
                ],
            ]);

            $payload = $this->buildBracketPayload($lockedTournament, includePrivate: true);
            $this->tracker->recordUpsert('tournament', $lockedTournament->id, $lockedTournament->tenant_id, $actor->id, (int) $lockedTournament->version, [
                'id' => (string) $lockedTournament->id,
                'status' => $lockedTournament->status,
                'format' => $lockedTournament->format,
                'version' => (int) $lockedTournament->version,
            ]);

            return $payload;
        });
    }

    /**
     * Submit or correct an official match result and automatically advance winners (and losers in double elim).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function submitResult(Tournament $tournament, TournamentMatch $match, User $actor, array $data): array
    {
        if (! $this->canManage($actor, $tournament)) {
            throw new AccessDeniedHttpException("You don't have permission to record results for this tournament.");
        }

        if ((int) $match->tournament_id !== (int) $tournament->id) {
            throw new UnprocessableEntityHttpException("That match isn't part of this tournament.");
        }

        return DB::transaction(function () use ($tournament, $match, $actor, $data): array {
            $lockedTournament = Tournament::query()->lockForUpdate()->findOrFail($tournament->id);
            $slot = TournamentMatch::query()->lockForUpdate()->findOrFail($match->id);

            $isCorrection = (bool) ($data['is_correction'] ?? false);
            if (in_array($slot->status, ['completed', 'walkover'], true) && ! $isCorrection) {
                throw new ConflictHttpException('This match already has an official result. Use the correction option to change it.');
            }

            if ($slot->participant1_id === null || $slot->participant2_id === null) {
                throw new UnprocessableEntityHttpException('Both sides need to be known before you can record a result.');
            }

            $walkover = (bool) ($data['walkover'] ?? false);
            $score = trim((string) ($data['score'] ?? ''));

            if (! $walkover && ! $this->isValidScoreString($score)) {
                throw new UnprocessableEntityHttpException('Enter the score like "11-7", or "11-8, 9-11, 11-6" for more than one game.');
            }

            $winnerId = (int) ($data['winner_id'] ?? 0);
            if (! in_array($winnerId, [(int) $slot->participant1_id, (int) $slot->participant2_id], true)) {
                throw new UnprocessableEntityHttpException('Choose one of the two sides as the winner.');
            }

            $loserId = $winnerId === (int) $slot->participant1_id
                ? (int) $slot->participant2_id
                : (int) $slot->participant1_id;

            $previousState = [
                'status' => $slot->status,
                'score' => $slot->score,
                'winner_id' => $slot->winner_id,
                'version' => (int) ($slot->getAttributes()['version'] ?? 1),
            ];

            $game = $slot->match_id === null ? null : GameMatch::query()->lockForUpdate()->find($slot->match_id);

            if ($slot->winner_id !== null && (int) $slot->winner_id !== $winnerId) {
                $this->ensureWinnerCanChange($slot, $game);
            }

            $newVersion = $previousState['version'] + 1;
            $slot->score = $walkover ? ($score !== '' ? $score : 'W/O') : $score;
            $slot->winner_id = $winnerId;
            $slot->status = $walkover ? 'walkover' : 'completed';
            $slot->dispute_reason = null;
            $slot->disputed_by = null;
            $slot->disputed_at = null;
            $slot->version = $newVersion;
            $slot->save();

            if ($game === null && $slot->tournament_category_id !== null && Divisions::has($lockedTournament)) {
                throw new ConflictHttpException('Open this match from the tournament page to score it.');
            }

            if ($game !== null) {
                $this->recordOnLiveMatch($slot, $game, $actor, $winnerId, $walkover);
            } else {
                // Advance winner into next match
                if ($slot->next_match_id !== null) {
                    $this->advanceIntoSlot((int) $slot->next_match_id, (int) ($slot->next_side ?? 0), $winnerId);
                }

                // Advance loser into losers bracket (Double Elimination)
                if ($slot->loser_next_match_id !== null) {
                    $this->advanceIntoSlot((int) $slot->loser_next_match_id, (int) ($slot->loser_next_side ?? 0), $loserId);
                }

                $this->settleMissingOpponents((int) $lockedTournament->id);
                $this->evaluateStageCompletion($lockedTournament, $slot, $winnerId, $loserId);
                $this->settleMissingOpponents((int) $lockedTournament->id);
            }

            MatchResultAudit::query()->create([
                'entity_type' => 'tournament_match',
                'entity_id' => $slot->id,
                'actor_id' => $actor->id,
                'action' => $isCorrection ? 'score_corrected' : 'result_submitted',
                'previous_state' => $previousState,
                'new_state' => [
                    'status' => $slot->status,
                    'score' => $slot->score,
                    'winner_id' => $slot->winner_id,
                    'version' => $newVersion,
                ],
                'notes' => isset($data['notes']) ? (string) $data['notes'] : null,
            ]);

            $this->tracker->recordUpsert('tournament_match', $slot->id, $lockedTournament->tenant_id, $actor->id, $newVersion, [
                'id' => (string) $slot->id,
                'tournament_id' => (string) $lockedTournament->id,
                'status' => $slot->status,
                'score' => $slot->score,
                'winner_id' => (string) $slot->winner_id,
                'version' => $newVersion,
            ]);

            return $this->buildBracketPayload($lockedTournament->fresh(), includePrivate: true);
        });
    }

    /**
     * Refuse a new winner once anything after this match depends on the old one.
     */
    private function ensureWinnerCanChange(TournamentMatch $slot, ?GameMatch $game): void
    {
        if ($game !== null && $game->status === 'completed') {
            throw new ConflictHttpException("This result is official and already counts toward player ratings, so its winner can't be changed.");
        }

        if ($slot->stage === 'pool') {
            $knockoutDrawn = TournamentMatch::query()
                ->where('tournament_id', $slot->tournament_id)
                ->where('stage', 'knockout')
                ->exists();

            if ($knockoutDrawn) {
                throw new ConflictHttpException("The knockout round is already drawn from the pool results, so this winner can't be changed.");
            }
        }

        $laterIds = array_filter([$slot->next_match_id, $slot->loser_next_match_id]);
        $laterStarted = TournamentMatch::query()
            ->whereIn('id', $laterIds)
            ->lockForUpdate()
            ->get()
            ->contains(function (TournamentMatch $later): bool {
                if ($later->winner_id !== null || in_array($later->status, ['in_progress', 'completed', 'walkover', 'disputed'], true)) {
                    return true;
                }

                return $later->match_id !== null && GameMatch::query()
                    ->whereKey($later->match_id)
                    ->whereNotIn('status', ['scheduled', 'voided'])
                    ->exists();
            });

        if ($laterStarted) {
            throw new ConflictHttpException("The next match has already started, so this winner can't be changed.");
        }
    }

    /**
     * Draw matches are scored on a live match. Finish it with the same result
     * so the scorer, the ratings and the bracket agree, and so the next
     * round's live match is created.
     */
    private function recordOnLiveMatch(
        TournamentMatch $slot,
        GameMatch $game,
        User $actor,
        int $winnerId,
        bool $walkover,
    ): void {
        if ($game->status === 'completed') {
            $game->score = $slot->score;
            $game->save();

            return;
        }

        $status = $slot->status;
        $winnerSide = $winnerId === (int) $slot->participant1_id ? 0 : 1;

        if ($walkover || $game->status === 'voided') {
            // Nobody played, so ratings stay as they are.
            if ($game->status !== 'voided') {
                $game->status = 'voided';
                $game->void_reason = 'Walkover';
                $game->ended_at ??= now();
                $game->save();
            }

            TournamentDraw::recordWinner($slot, $winnerId, (string) $slot->score);
        } elseif (! MatchEngine::completeWithWinner($game, (int) $actor->id, $winnerSide, $slot->score)) {
            throw new ConflictHttpException('This match already has a result.');
        }

        $slot->refresh();
        $slot->status = $status;
        $slot->save();
    }

    /**
     * Move a team on when its losers bracket opponent can never arrive. A bye
     * in the winners bracket has no loser to send down, so without this the
     * draw stops for any entry count that isn't 4, 8, 16 and so on.
     */
    private function settleMissingOpponents(int $tournamentId): void
    {
        do {
            $changed = false;
            $slots = TournamentMatch::query()
                ->where('tournament_id', $tournamentId)
                ->where('stage', 'knockout')
                ->orderBy('id')
                ->get();

            foreach ($slots as $slot) {
                if ($slot->bracket_side !== 'losers' || $slot->winner_id !== null || $slot->bye
                    || ! in_array($slot->status, ['pending', 'ready', 'scheduled'], true)) {
                    continue;
                }

                $teams = array_values(array_filter([$slot->participant1_id, $slot->participant2_id]));

                if (count($teams) === 2
                    || $this->canStillReceiveEntry($slots, $slot, 0)
                    || $this->canStillReceiveEntry($slots, $slot, 1)) {
                    continue;
                }

                $slot->bye = true;
                $slot->winner_id = $teams[0] ?? null;
                $slot->status = $teams === [] ? 'cancelled' : 'bye';
                $slot->save();

                if ($slot->winner_id !== null && $slot->next_match_id !== null) {
                    $this->advanceIntoSlot((int) $slot->next_match_id, (int) ($slot->next_side ?? 0), (int) $slot->winner_id);
                }

                // Later rounds read the places this just changed.
                $changed = true;

                break;
            }
        } while ($changed);
    }

    /**
     * Whether an earlier match can still send an entry to an empty place.
     *
     * @param  Collection<int, TournamentMatch>  $slots
     */
    private function canStillReceiveEntry(Collection $slots, TournamentMatch $target, int $side): bool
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
     * Mark a tournament match result as disputed with audit logging.
     *
     * @return array<string, mixed>
     */
    public function disputeResult(Tournament $tournament, TournamentMatch $match, User $actor, string $reason): array
    {
        $isParticipant = TournamentParticipant::query()
            ->where('tournament_id', $tournament->id)
            ->whereIn('id', array_filter([$match->participant1_id, $match->participant2_id]))
            ->where(fn ($q) => $q->where('user_id', $actor->id)->orWhere('partner_id', $actor->id))
            ->exists();

        if (! $isParticipant && ! $this->canManage($actor, $tournament)) {
            throw new AccessDeniedHttpException('Only the players in this match and the organizers can dispute its result.');
        }

        if ((int) $match->tournament_id !== (int) $tournament->id) {
            throw new UnprocessableEntityHttpException("That match isn't part of this tournament.");
        }

        return DB::transaction(function () use ($tournament, $match, $actor, $reason): array {
            $slot = TournamentMatch::query()->lockForUpdate()->findOrFail($match->id);
            $prev = ['status' => $slot->status, 'score' => $slot->score, 'winner_id' => $slot->winner_id];

            $slot->status = 'disputed';
            $slot->dispute_reason = mb_substr(trim($reason), 0, 500);
            $slot->disputed_by = $actor->id;
            $slot->disputed_at = now();
            $slot->version = ((int) ($slot->getAttributes()['version'] ?? 1)) + 1;
            $slot->save();

            MatchResultAudit::query()->create([
                'entity_type' => 'tournament_match',
                'entity_id' => $slot->id,
                'actor_id' => $actor->id,
                'action' => 'disputed',
                'previous_state' => $prev,
                'new_state' => ['status' => 'disputed', 'dispute_reason' => $slot->dispute_reason],
                'notes' => $slot->dispute_reason,
            ]);

            return $this->buildBracketPayload($tournament->fresh(), includePrivate: true);
        });
    }

    /**
     * Update tournament bracket settings (format, seeding, visibility, manual seeds) before start.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function updateSettings(Tournament $tournament, User $actor, array $data): array
    {
        if (! $this->canManage($actor, $tournament)) {
            throw new AccessDeniedHttpException("You don't have permission to change this bracket.");
        }

        if (isset($data['format']) && in_array($data['format'], self::FORMATS, true)) {
            $tournament->format = (string) $data['format'];
        }
        if (isset($data['seeding_mode']) && in_array($data['seeding_mode'], ['rating', 'manual', 'random'], true)) {
            $tournament->seeding_mode = (string) $data['seeding_mode'];
        }
        if (isset($data['pools']) && is_numeric($data['pools'])) {
            $tournament->pools = max(2, min(4, (int) $data['pools']));
        }
        if (isset($data['visibility']) && in_array($data['visibility'], ['public', 'unlisted', 'private'], true)) {
            $tournament->visibility = (string) $data['visibility'];
            if ($tournament->visibility === 'unlisted' && empty($tournament->share_token)) {
                $tournament->share_token = bin2hex(random_bytes(24));
            }
        }
        if (isset($data['manual_seeds']) && is_array($data['manual_seeds'])) {
            foreach ($data['manual_seeds'] as $participantId => $seed) {
                TournamentParticipant::query()
                    ->where('tournament_id', $tournament->id)
                    ->where('id', (int) $participantId)
                    ->update(['seed' => max(1, (int) $seed)]);
            }
        }

        $tournament->save();

        return $this->buildBracketPayload($tournament->fresh(), includePrivate: true);
    }

    /**
     * Publish or unpublish the bracket with visibility control.
     *
     * @return array<string, mixed>
     */
    public function setPublication(Tournament $tournament, User $actor, bool $publish, ?string $visibility = null): array
    {
        if (! $this->canManage($actor, $tournament)) {
            throw new AccessDeniedHttpException("You don't have permission to share this bracket.");
        }

        if ($publish) {
            $targetVis = in_array($visibility, ['public', 'unlisted'], true) ? $visibility : 'public';
            $tournament->visibility = $targetVis;
            $tournament->published_at = $tournament->published_at ?? now();
            if (empty($tournament->share_token)) {
                $tournament->share_token = bin2hex(random_bytes(24));
            }
        } else {
            $tournament->visibility = 'private';
            $tournament->published_at = null;
        }

        $tournament->save();

        MatchResultAudit::query()->create([
            'entity_type' => 'tournament',
            'entity_id' => $tournament->id,
            'actor_id' => $actor->id,
            'action' => $publish ? 'published' : 'unpublished',
            'new_state' => ['visibility' => $tournament->visibility, 'published_at' => $tournament->published_at?->toIso8601String()],
        ]);

        return $this->buildBracketPayload($tournament->fresh(), includePrivate: true);
    }

    /**
     * Build the bracket payload for either organizers or sanitized public viewers.
     *
     * Only people in the tournament see the full names of players who limited their
     * profile, and why a result is disputed.
     *
     * @return array<string, mixed>
     */
    public function buildBracketPayload(Tournament $tournament, bool $includePrivate = false, bool $isInTournament = false): array
    {
        $isTrusted = $includePrivate || $isInTournament;
        $tournament->loadMissing(['tenant']);

        $entries = TournamentParticipant::query()
            ->with(['user:id,name,avatar,gender', 'user.playerProfile', 'partner:id,name,avatar,gender', 'partner.playerProfile'])
            ->where('tournament_id', $tournament->id)
            ->orderByRaw('CASE WHEN seed IS NULL THEN 999999 ELSE seed END ASC')
            ->orderBy('id')
            ->get();

        $entryMap = $entries->keyBy('id');

        $matches = TournamentMatch::query()
            ->with(['court:id,name'])
            ->where('tournament_id', $tournament->id)
            // Places nobody can reach, and a reset match that wasn't needed.
            ->where('status', '!=', 'cancelled')
            ->orderBy('stage')
            ->orderBy('bracket_side')
            ->orderBy('pool')
            ->orderBy('round_number')
            ->orderBy('match_number')
            ->get();

        $formatEntry = static function (?TournamentParticipant $p) use ($isTrusted): ?array {
            if ($p === null) {
                return null;
            }
            $name = $p->team_name ?: PublicPlayer::card($p->user, $isTrusted)['name']
                .($p->partner ? ' / '.PublicPlayer::card($p->partner, $isTrusted)['name'] : '');

            return [
                'id' => (string) $p->id,
                'name' => $name,
                'seed' => $p->seed !== null ? (int) $p->seed : null,
            ];
        };

        $publicBase = (string) config('brackets.public_url', 'http://localhost:5174');
        $visibility = (string) ($tournament->getAttributes()['visibility'] ?? 'public');
        $shareToken = $tournament->getAttributes()['share_token'] ?? null;
        $publicUrl = "{$publicBase}/tournaments/{$tournament->slug}/bracket"
            .($visibility === 'unlisted' && $shareToken ? "?token={$shareToken}" : '');

        $divisions = Divisions::of($tournament);
        $standings = $divisions->isEmpty()
            ? $this->computeStandings($entries, $matches, $formatEntry)
            : $divisions->flatMap(fn (TournamentCategory $division): array => array_map(
                fn (array $table): array => $table + ['division_id' => (string) $division->id],
                $this->computeStandings($entries, $matches->where('tournament_category_id', $division->id), $formatEntry),
            ))->values()->all();

        $champion = $tournament->champion_participant_id ? $formatEntry($entryMap->get($tournament->champion_participant_id)) : null;
        $runnerUp = $tournament->runner_up_participant_id ? $formatEntry($entryMap->get($tournament->runner_up_participant_id)) : null;
        $thirdPlace = $tournament->third_place_participant_id ? $formatEntry($entryMap->get($tournament->third_place_participant_id)) : null;

        $lastUpdated = $matches->max('updated_at') ?? $tournament->updated_at;

        return [
            'tournament' => [
                'id' => (string) $tournament->id,
                'slug' => $tournament->slug,
                'name' => $tournament->name,
                'description' => $tournament->description,
                'banner_image' => $tournament->banner_image,
                'format' => $tournament->format,
                'match_type' => $tournament->match_type,
                'status' => $tournament->status,
                'seeding_mode' => $tournament->getAttributes()['seeding_mode'] ?? 'rating',
                'pools' => $tournament->pools,
                'starts_at' => $tournament->starts_at?->toIso8601String(),
                'ends_at' => $tournament->ends_at?->toIso8601String(),
                'venue' => [
                    'id' => $tournament->tenant_id !== null ? (string) $tournament->tenant_id : null,
                    'name' => EventPlace::name($tournament),
                ],
                'visibility' => $visibility,
                'published_at' => $tournament->published_at?->toIso8601String(),
                'share_url' => $publicUrl,
                'share_token' => $includePrivate ? $shareToken : null,
                'version' => (int) ($tournament->getAttributes()['version'] ?? 1),
            ],
            'participants' => $entries->map(fn (TournamentParticipant $p): array => [
                'id' => (string) $p->id,
                'name' => $formatEntry($p)['name'] ?? 'Player',
                'seed' => $p->seed !== null ? (int) $p->seed : null,
                'status' => $p->status,
                'division_id' => $p->tournament_category_id !== null ? (string) $p->tournament_category_id : null,
            ])->values()->all(),
            'divisions' => $divisions->map(fn (TournamentCategory $division): array => [
                'id' => (string) $division->id,
                'name' => $division->name,
                'format' => $division->format,
                'match_type' => $division->match_type,
                'status' => Divisions::status($tournament, $division),
                'podium' => $this->places(
                    $formatEntry($entryMap->get($division->champion_participant_id)),
                    $formatEntry($entryMap->get($division->runner_up_participant_id)),
                    $formatEntry($entryMap->get($division->third_place_participant_id)),
                ),
            ])->values()->all(),
            'matches' => $matches->map(fn (TournamentMatch $m): array => [
                'id' => (string) $m->id,
                'match_id' => $m->match_id !== null ? (string) $m->match_id : null,
                'stage' => $m->stage,
                'division_id' => $m->tournament_category_id !== null ? (string) $m->tournament_category_id : null,
                'bracket_side' => $m->getAttributes()['bracket_side'] ?? 'winners',
                'pool' => $m->pool,
                'round' => (int) $m->round_number,
                'round_name' => $m->getAttributes()['round_name'] ?? "Round {$m->round_number}",
                'match_number' => (int) $m->match_number,
                'court' => $m->court ? ['id' => (string) $m->court->id, 'name' => $m->court->name] : null,
                'scheduled_at' => $m->scheduled_at?->toIso8601String(),
                'bye' => (bool) $m->bye,
                'entries' => [
                    $m->participant1_id ? $formatEntry($entryMap->get($m->participant1_id)) : null,
                    $m->participant2_id ? $formatEntry($entryMap->get($m->participant2_id)) : null,
                ],
                'winner_id' => $m->winner_id !== null ? (string) $m->winner_id : null,
                'next_match_id' => $m->next_match_id !== null ? (string) $m->next_match_id : null,
                'next_side' => $m->next_side,
                'loser_next_match_id' => ($m->getAttributes()['loser_next_match_id'] ?? null) !== null ? (string) $m->getAttributes()['loser_next_match_id'] : null,
                'score' => $m->score,
                'status' => $m->status,
                'dispute_reason' => $isTrusted ? ($m->getAttributes()['dispute_reason'] ?? null) : null,
                'version' => (int) ($m->getAttributes()['version'] ?? 1),
            ])->values()->all(),
            'standings' => $standings,
            'champion' => $champion,
            'podium' => $this->places($champion, $runnerUp, $thirdPlace),
            'last_updated_at' => $lastUpdated ? Carbon::parse($lastUpdated)->toIso8601String() : now()->toIso8601String(),
        ];
    }

    /**
     * @param  array<string, mixed>|null  $champion
     * @param  array<string, mixed>|null  $runnerUp
     * @param  array<string, mixed>|null  $thirdPlace
     * @return list<array{position: int, label: string, entry: array<string, mixed>}>
     */
    private function places(?array $champion, ?array $runnerUp, ?array $thirdPlace): array
    {
        return array_values(array_filter([
            $champion ? ['position' => 1, 'label' => 'Champion', 'entry' => $champion] : null,
            $runnerUp ? ['position' => 2, 'label' => 'Runner-up', 'entry' => $runnerUp] : null,
            $thirdPlace ? ['position' => 3, 'label' => '3rd Place', 'entry' => $thirdPlace] : null,
        ]));
    }

    /**
     * @param  Collection<int, TournamentParticipant>  $entries
     * @param  array<string|int, int>|null  $manualSeeds
     * @return Collection<int, TournamentParticipant>
     */
    private function applySeeding(Collection $entries, string $mode, ?array $manualSeeds): Collection
    {
        if ($mode === 'random') {
            $ordered = $entries->shuffle()->values();
        } elseif ($mode === 'manual') {
            if (is_array($manualSeeds)) {
                foreach ($entries as $entry) {
                    if (isset($manualSeeds[$entry->id])) {
                        $entry->seed = max(1, (int) $manualSeeds[$entry->id]);
                    }
                }
            }
            $ordered = $entries->sortBy(fn (TournamentParticipant $p): array => [
                $p->seed ?? 999999,
                $p->id,
            ])->values();
        } else {
            $ordered = $entries->sortByDesc(fn (TournamentParticipant $p): int => (int) ($p->rating ?? 1000))->values();
        }

        foreach ($ordered as $index => $entry) {
            $entry->seed = $index + 1;
            $entry->save();
        }

        return $ordered;
    }

    /**
     * @return list<int>
     */
    private function resolveCourtIds(Tournament $tournament): array
    {
        $configured = is_array($tournament->court_ids) ? array_map('intval', $tournament->court_ids) : [];
        if ($configured !== []) {
            return array_values($configured);
        }

        if ($tournament->tenant_id !== null) {
            return Court::query()
                ->where('tenant_id', $tournament->tenant_id)
                ->where('is_active', true)
                ->pluck('id')
                ->map(fn ($id): int => (int) $id)
                ->values()
                ->all();
        }

        return [];
    }

    /**
     * @param  Collection<int, TournamentParticipant>  $seeded
     * @param  list<int>  $courtIds
     */
    private function buildSingleElimination(
        Tournament $tournament,
        Collection $seeded,
        array $courtIds,
        CarbonInterface $startsAt,
        string $stage = 'knockout',
    ): void {
        $count = $seeded->count();
        $size = (int) (2 ** max(1, (int) ceil(log(max($count, 2), 2))));
        $totalRounds = (int) log($size, 2);
        $order = $this->seedOrder($size);

        /** @var array<int, list<TournamentMatch>> $rounds */
        $rounds = [];
        $matchCounter = 1;

        for ($r = 1; $r <= $totalRounds; $r++) {
            $matchesInRound = (int) ($size / (2 ** $r));
            $roundName = $this->eliminationRoundName($r, $totalRounds);
            $rounds[$r] = [];

            for ($m = 0; $m < $matchesInRound; $m++) {
                $p1 = null;
                $p2 = null;
                if ($r === 1) {
                    $s1 = $order[$m * 2] - 1;
                    $s2 = $order[$m * 2 + 1] - 1;
                    $p1 = $seeded->get($s1)?->id;
                    $p2 = $seeded->get($s2)?->id;
                }

                $isBye = $r === 1 && (($p1 !== null) xor ($p2 !== null));
                $courtId = $courtIds !== [] ? $courtIds[($matchCounter - 1) % count($courtIds)] : null;

                $rounds[$r][$m] = TournamentMatch::query()->create([
                    'tournament_id' => $tournament->id,
                    'court_id' => $courtId,
                    'round_number' => $r,
                    'match_number' => $matchCounter++,
                    'stage' => $stage,
                    'bracket_side' => 'winners',
                    'round_name' => $roundName,
                    'bye' => $isBye,
                    'participant1_id' => $p1,
                    'participant2_id' => $p2,
                    'winner_id' => $isBye ? ($p1 ?? $p2) : null,
                    'status' => $isBye ? 'bye' : (($p1 !== null && $p2 !== null) ? 'ready' : 'pending'),
                    'scheduled_at' => $startsAt->copy()->addMinutes(($r - 1) * 45),
                ]);
            }
        }

        // Wire next_match_id & auto-advance Round 1 BYEs
        for ($r = 1; $r < $totalRounds; $r++) {
            foreach ($rounds[$r] as $idx => $slot) {
                $next = $rounds[$r + 1][(int) floor($idx / 2)];
                $nextSide = $idx % 2;
                $slot->next_match_id = $next->id;
                $slot->next_side = $nextSide;
                $slot->save();

                if ($slot->bye && $slot->winner_id !== null) {
                    $this->advanceIntoSlot($next->id, $nextSide, (int) $slot->winner_id);
                }
            }
        }
    }

    /**
     * Builds Winners Bracket + Losers Bracket + Grand Final with automatic loser drop-down wiring.
     *
     * @param  Collection<int, TournamentParticipant>  $seeded
     * @param  list<int>  $courtIds
     */
    private function buildDoubleElimination(
        Tournament $tournament,
        Collection $seeded,
        array $courtIds,
        CarbonInterface $startsAt,
    ): void {
        $count = $seeded->count();
        $size = (int) (2 ** max(1, (int) ceil(log(max($count, 2), 2))));
        $wRoundsCount = (int) log($size, 2);
        $order = $this->seedOrder($size);

        /** @var array<int, list<TournamentMatch>> $winners */
        $winners = [];
        $matchCounter = 1;

        // 1. Winners Bracket
        for ($r = 1; $r <= $wRoundsCount; $r++) {
            $matchesInRound = (int) ($size / (2 ** $r));
            $roundName = $r === $wRoundsCount ? 'Winners Final' : "Winners Round {$r}";
            $winners[$r] = [];

            for ($m = 0; $m < $matchesInRound; $m++) {
                $p1 = null;
                $p2 = null;
                if ($r === 1) {
                    $p1 = $seeded->get($order[$m * 2] - 1)?->id;
                    $p2 = $seeded->get($order[$m * 2 + 1] - 1)?->id;
                }
                $isBye = $r === 1 && (($p1 !== null) xor ($p2 !== null));
                $courtId = $courtIds !== [] ? $courtIds[($matchCounter - 1) % count($courtIds)] : null;

                $winners[$r][$m] = TournamentMatch::query()->create([
                    'tournament_id' => $tournament->id,
                    'court_id' => $courtId,
                    'round_number' => $r,
                    'match_number' => $matchCounter++,
                    'stage' => 'knockout',
                    'bracket_side' => 'winners',
                    'round_name' => $roundName,
                    'bye' => $isBye,
                    'participant1_id' => $p1,
                    'participant2_id' => $p2,
                    'winner_id' => $isBye ? ($p1 ?? $p2) : null,
                    'status' => $isBye ? 'bye' : (($p1 !== null && $p2 !== null) ? 'ready' : 'pending'),
                    'scheduled_at' => $startsAt->copy()->addMinutes(($r - 1) * 45),
                ]);
            }
        }

        // 2. Losers Bracket (exists when size >= 4)
        /** @var array<int, list<TournamentMatch>> $losers */
        $losers = [];
        $lRoundsCount = max(0, ($wRoundsCount - 1) * 2);

        for ($lr = 1; $lr <= $lRoundsCount; $lr++) {
            $matchesInLRound = (int) max(1, $size / (2 ** ((int) floor(($lr + 1) / 2) + 1)));
            $losers[$lr] = [];
            for ($m = 0; $m < $matchesInLRound; $m++) {
                $courtId = $courtIds !== [] ? $courtIds[($matchCounter - 1) % count($courtIds)] : null;
                $losers[$lr][$m] = TournamentMatch::query()->create([
                    'tournament_id' => $tournament->id,
                    'court_id' => $courtId,
                    'round_number' => $lr,
                    'match_number' => $matchCounter++,
                    'stage' => 'knockout',
                    'bracket_side' => 'losers',
                    'round_name' => $lr === $lRoundsCount ? 'Losers Final' : "Losers Round {$lr}",
                    'bye' => false,
                    'status' => 'pending',
                    'scheduled_at' => $startsAt->copy()->addMinutes($lr * 45),
                ]);
            }
        }

        // 3. Grand Final
        $grandFinal = TournamentMatch::query()->create([
            'tournament_id' => $tournament->id,
            'court_id' => $courtIds[0] ?? null,
            'round_number' => $wRoundsCount + 1,
            'match_number' => $matchCounter++,
            'stage' => 'knockout',
            'bracket_side' => 'grand_final',
            'round_name' => 'Grand Final',
            'bye' => false,
            'status' => 'pending',
            'scheduled_at' => $startsAt->copy()->addMinutes(($lRoundsCount + 1) * 45),
        ]);

        // Wire Winners Bracket progression + loser drop-downs
        for ($r = 1; $r <= $wRoundsCount; $r++) {
            foreach ($winners[$r] as $idx => $slot) {
                if ($r < $wRoundsCount) {
                    $next = $winners[$r + 1][(int) floor($idx / 2)];
                    $slot->next_match_id = $next->id;
                    $slot->next_side = $idx % 2;
                } else {
                    $slot->next_match_id = $grandFinal->id;
                    $slot->next_side = 0;
                }

                // Wire loser drop-down to Losers Bracket
                if ($lRoundsCount > 0) {
                    if ($r === 1) {
                        $lTarget = $losers[1][(int) floor($idx / 2)];
                        $slot->loser_next_match_id = $lTarget->id;
                        $slot->loser_next_side = $idx % 2;
                    } else {
                        $targetLRound = ($r - 1) * 2;
                        if (isset($losers[$targetLRound])) {
                            $lTarget = $losers[$targetLRound][$idx % count($losers[$targetLRound])];
                            $slot->loser_next_match_id = $lTarget->id;
                            $slot->loser_next_side = 1;
                        }
                    }
                } else {
                    // With two entries there is no losers bracket: the loser
                    // gets a second chance in the grand final.
                    $slot->loser_next_match_id = $grandFinal->id;
                    $slot->loser_next_side = 1;
                }

                $slot->save();

                if ($slot->bye && $slot->winner_id !== null && $slot->next_match_id !== null) {
                    $this->advanceIntoSlot($slot->next_match_id, (int) ($slot->next_side ?? 0), (int) $slot->winner_id);
                }
            }
        }

        // Wire Losers Bracket progression -> Grand Final
        for ($lr = 1; $lr <= $lRoundsCount; $lr++) {
            foreach ($losers[$lr] as $idx => $slot) {
                if ($lr < $lRoundsCount) {
                    $nextList = $losers[$lr + 1];
                    $nextIdx = count($nextList) === count($losers[$lr]) ? $idx : (int) floor($idx / 2);
                    $slot->next_match_id = $nextList[$nextIdx]->id;
                    $slot->next_side = count($nextList) === count($losers[$lr]) ? 0 : ($idx % 2);
                } else {
                    $slot->next_match_id = $grandFinal->id;
                    $slot->next_side = 1;
                }
                $slot->save();
            }
        }
    }

    /**
     * @param  Collection<int, TournamentParticipant>  $seeded
     * @param  list<int>  $courtIds
     */
    private function buildRoundRobin(
        Tournament $tournament,
        Collection $seeded,
        array $courtIds,
        CarbonInterface $startsAt,
        string $stage,
        ?string $pool,
        int &$matchCounter = 1,
    ): void {
        $ids = $seeded->pluck('id')->map(fn ($id): int => (int) $id)->values()->all();
        $rounds = $this->roundRobinPairs($ids);

        foreach ($rounds as $rIdx => $pairs) {
            $roundNumber = $rIdx + 1;
            foreach ($pairs as [$p1, $p2]) {
                $courtId = $courtIds !== [] ? $courtIds[($matchCounter - 1) % count($courtIds)] : null;
                TournamentMatch::query()->create([
                    'tournament_id' => $tournament->id,
                    'court_id' => $courtId,
                    'round_number' => $roundNumber,
                    'match_number' => $matchCounter++,
                    'stage' => $stage,
                    'bracket_side' => 'winners',
                    'pool' => $pool,
                    'round_name' => $pool ? "Pool {$pool} · Round {$roundNumber}" : "Round {$roundNumber}",
                    'bye' => false,
                    'participant1_id' => $p1,
                    'participant2_id' => $p2,
                    'status' => 'ready',
                    'scheduled_at' => $startsAt->copy()->addMinutes($rIdx * 35),
                ]);
            }
        }
    }

    /**
     * @param  Collection<int, TournamentParticipant>  $seeded
     * @param  list<int>  $courtIds
     */
    private function buildPools(
        Tournament $tournament,
        Collection $seeded,
        array $courtIds,
        CarbonInterface $startsAt,
    ): void {
        $poolCount = max(2, min(4, (int) ($tournament->pools ?? 2)));
        $labels = ['A', 'B', 'C', 'D'];

        /** @var array<int, Collection<int, TournamentParticipant>> $buckets */
        $buckets = [];
        for ($i = 0; $i < $poolCount; $i++) {
            $buckets[$i] = collect();
        }

        // Snake seeding across pools
        foreach ($seeded->values() as $idx => $entry) {
            $lap = (int) floor($idx / $poolCount);
            $pos = $idx % $poolCount;
            $bucketIdx = $lap % 2 === 0 ? $pos : $poolCount - 1 - $pos;
            $buckets[$bucketIdx]->push($entry);
        }

        $matchCounter = 1;
        foreach ($buckets as $i => $poolEntries) {
            if ($poolEntries->count() >= 2) {
                $this->buildRoundRobin($tournament, $poolEntries, $courtIds, $startsAt, 'pool', $labels[$i], $matchCounter);
            }
        }
    }

    private function advanceIntoSlot(int $nextMatchId, int $side, int $participantId): void
    {
        $next = TournamentMatch::query()->lockForUpdate()->find($nextMatchId);
        if ($next === null) {
            return;
        }

        if ($side === 0) {
            $next->participant1_id = $participantId;
        } else {
            $next->participant2_id = $participantId;
        }

        if ($next->participant1_id !== null && $next->participant2_id !== null && $next->status === 'pending') {
            $next->status = 'ready';
        }
        $next->version = ((int) ($next->getAttributes()['version'] ?? 1)) + 1;
        $next->save();
    }

    private function evaluateStageCompletion(Tournament $tournament, TournamentMatch $slot, int $winnerId, int $loserId): void
    {
        if ($slot->stage === 'knockout') {
            $isFinal = $slot->next_match_id === null
                && (
                    ($tournament->format === 'double_elimination' || $tournament->format === 'pool_double_elimination')
                        ? ($slot->getAttributes()['bracket_side'] ?? 'winners') === 'grand_final'
                        : true
                );

            if ($isFinal) {
                $tournament->champion_participant_id = $winnerId;
                $tournament->runner_up_participant_id = $loserId;
                $tournament->status = 'completed';
                $tournament->save();
            }

            return;
        }

        if ($slot->stage === 'round_robin') {
            $remaining = TournamentMatch::query()
                ->where('tournament_id', $tournament->id)
                ->where('stage', 'round_robin')
                ->whereNull('winner_id')
                ->count();

            if ($remaining === 0) {
                $entries = TournamentParticipant::query()->where('tournament_id', $tournament->id)->get();
                $matches = TournamentMatch::query()->where('tournament_id', $tournament->id)->where('stage', 'round_robin')->get();
                $standings = $this->computeStandings($entries, $matches, fn (?TournamentParticipant $p): ?array => $p ? ['id' => (string) $p->id, 'name' => '', 'seed' => $p->seed] : null);
                $rows = $standings[0]['rows'] ?? [];
                $tournament->champion_participant_id = isset($rows[0]['entry']['id']) ? (int) $rows[0]['entry']['id'] : $winnerId;
                $tournament->runner_up_participant_id = isset($rows[1]['entry']['id']) ? (int) $rows[1]['entry']['id'] : null;
                $tournament->third_place_participant_id = isset($rows[2]['entry']['id']) ? (int) $rows[2]['entry']['id'] : null;
                $tournament->status = 'completed';
                $tournament->save();
            }

            return;
        }

        if ($slot->stage === 'pool') {
            $remainingPools = TournamentMatch::query()
                ->where('tournament_id', $tournament->id)
                ->where('stage', 'pool')
                ->whereNull('winner_id')
                ->count();

            if ($remainingPools > 0) {
                return;
            }

            $entries = TournamentParticipant::query()->where('tournament_id', $tournament->id)->get();
            $poolMatches = TournamentMatch::query()->where('tournament_id', $tournament->id)->where('stage', 'pool')->get();
            $standings = $this->computeStandings($entries, $poolMatches, fn (?TournamentParticipant $p): ?array => $p ? ['id' => (string) $p->id, 'name' => '', 'seed' => $p->seed] : null);

            if ($tournament->format === 'pool_play') {
                $allRows = collect($standings)->flatMap(fn ($s) => $s['rows'])->sortByDesc('wins')->values();
                $tournament->champion_participant_id = isset($allRows[0]['entry']['id']) ? (int) $allRows[0]['entry']['id'] : $winnerId;
                $tournament->runner_up_participant_id = isset($allRows[1]['entry']['id']) ? (int) $allRows[1]['entry']['id'] : null;
                $tournament->status = 'completed';
                $tournament->save();

                return;
            }

            // Auto-generate knockout stage (Single or Double Elimination) from top 2 of each pool
            $alreadyHasKnockout = TournamentMatch::query()
                ->where('tournament_id', $tournament->id)
                ->where('stage', 'knockout')
                ->exists();

            if (! $alreadyHasKnockout) {
                $advancingIds = collect($standings)
                    ->flatMap(fn ($group) => array_slice($group['rows'], 0, 2))
                    ->map(fn ($row): int => (int) $row['entry']['id'])
                    ->unique()
                    ->values();

                $entryMap = $entries->keyBy('id');
                $advancing = $advancingIds->map(fn (int $id) => $entryMap->get($id))->filter()->values();

                if ($advancing->count() >= 2) {
                    $courtIds = $this->resolveCourtIds($tournament);
                    if ($tournament->format === 'pool_double_elimination') {
                        $this->buildDoubleElimination($tournament, $advancing, $courtIds, now()->addMinutes(15));
                    } else {
                        $this->buildSingleElimination($tournament, $advancing, $courtIds, now()->addMinutes(15), 'knockout');
                    }
                }
            }
        }
    }

    /**
     * @param  Collection<int, TournamentParticipant>  $entries
     * @param  Collection<int, TournamentMatch>  $matches
     * @param  callable(?TournamentParticipant): (?array<string, mixed>)  $formatEntry
     * @return list<array<string, mixed>>
     */
    private function computeStandings(Collection $entries, Collection $matches, callable $formatEntry): array
    {
        $tableMatches = $matches->filter(fn (TournamentMatch $m): bool => in_array($m->stage, ['round_robin', 'pool'], true));
        if ($tableMatches->isEmpty()) {
            return [];
        }

        $entryMap = $entries->keyBy('id');
        $groups = $tableMatches->groupBy(fn (TournamentMatch $m): string => $m->pool ?? '__all__');
        $out = [];

        foreach ($groups as $poolKey => $poolMatches) {
            /** @var array<int, array<string, mixed>> $stats */
            $stats = [];
            foreach ($poolMatches as $m) {
                foreach ([$m->participant1_id, $m->participant2_id] as $pid) {
                    if ($pid !== null && ! isset($stats[(int) $pid])) {
                        $stats[(int) $pid] = [
                            'id' => (string) $pid,
                            'entry' => $formatEntry($entryMap->get((int) $pid)),
                            'played' => 0,
                            'wins' => 0,
                            'losses' => 0,
                            'points_for' => 0,
                            'points_against' => 0,
                            'diff' => 0,
                        ];
                    }
                }

                if ($m->winner_id !== null && $m->participant1_id !== null && $m->participant2_id !== null) {
                    $p1 = (int) $m->participant1_id;
                    $p2 = (int) $m->participant2_id;
                    [$pts1, $pts2] = $this->parseTotalPoints((string) $m->score);

                    $stats[$p1]['played']++;
                    $stats[$p2]['played']++;
                    $stats[$p1]['points_for'] += $pts1;
                    $stats[$p1]['points_against'] += $pts2;
                    $stats[$p2]['points_for'] += $pts2;
                    $stats[$p2]['points_against'] += $pts1;

                    if ((int) $m->winner_id === $p1) {
                        $stats[$p1]['wins']++;
                        $stats[$p2]['losses']++;
                    } else {
                        $stats[$p2]['wins']++;
                        $stats[$p1]['losses']++;
                    }
                }
            }

            foreach ($stats as &$row) {
                $row['diff'] = $row['points_for'] - $row['points_against'];
            }
            unset($row);

            $rows = array_values($stats);
            usort($rows, static fn (array $a, array $b): int => ($b['wins'] <=> $a['wins'])
                ?: ($b['diff'] <=> $a['diff'])
                ?: ($b['points_for'] <=> $a['points_for']));

            $out[] = [
                'pool' => $poolKey === '__all__' ? null : $poolKey,
                'rows' => $rows,
            ];
        }

        return $out;
    }

    /**
     * @return list<int>
     */
    private function seedOrder(int $size): array
    {
        $order = [1];
        while (count($order) < $size) {
            $n = count($order) * 2;
            $next = [];
            foreach ($order as $s) {
                $next[] = $s;
                $next[] = $n + 1 - $s;
            }
            $order = $next;
        }

        return $order;
    }

    /**
     * @param  list<int>  $ids
     * @return list<list<array{0: int, 1: int}>>
     */
    private function roundRobinPairs(array $ids): array
    {
        if (count($ids) % 2 === 1) {
            $ids[] = -1;
        }
        $n = count($ids);
        $rounds = [];
        for ($r = 0; $r < $n - 1; $r++) {
            $pairs = [];
            for ($i = 0; $i < $n / 2; $i++) {
                $a = $ids[$i];
                $b = $ids[$n - 1 - $i];
                if ($a !== -1 && $b !== -1) {
                    $pairs[] = [$a, $b];
                }
            }
            $rounds[] = $pairs;
            $last = array_pop($ids);
            array_splice($ids, 1, 0, [$last]);
        }

        return $rounds;
    }

    private function eliminationRoundName(int $round, int $totalRounds): string
    {
        $remaining = $totalRounds - $round;

        return match ($remaining) {
            0 => 'Final',
            1 => 'Semifinals',
            2 => 'Quarterfinals',
            default => "Round {$round}",
        };
    }

    private function isValidScoreString(string $score): bool
    {
        if ($score === '') {
            return false;
        }
        $sets = array_map('trim', explode(',', $score));
        foreach ($sets as $set) {
            if (! preg_match('/^\d{1,2}\s*-\s*\d{1,2}$/', $set)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function parseTotalPoints(string $score): array
    {
        $p1 = 0;
        $p2 = 0;
        foreach (explode(',', $score) as $set) {
            if (preg_match('/(\d{1,2})\s*-\s*(\d{1,2})/', trim($set), $m)) {
                $p1 += (int) $m[1];
                $p2 += (int) $m[2];
            }
        }

        return [$p1, $p2];
    }
}
