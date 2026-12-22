<?php

namespace App\Services\Brackets;

use App\Enums\CourtAllocationStatus;
use App\Enums\MatchLifecycleStatus;
use App\Enums\ParticipantState;
use App\Models\MatchResultAudit;
use App\Models\OpenPlayCourtAllocation;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlayRotationHistory;
use App\Models\OpenPlaySession;
use App\Models\TenantUser;
use App\Models\User;
use App\Services\Sync\SyncChangeTracker;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

class OpenPlayBracketService
{
    public const array FORMATS = [
        'random',
        'round_robin',
        'winner_stays',
        'king_of_the_court',
        'rotating_partners',
        'rotating_opponents',
    ];

    public function __construct(
        private readonly SyncChangeTracker $tracker,
    ) {}

    public function canManage(User $user, OpenPlaySession $session): bool
    {
        if ($user->hasRole('admin') || $user->hasRole('sysadmin')) {
            return true;
        }

        if ((int) $session->host_id === (int) $user->id) {
            return true;
        }

        if ($session->tenant_id !== null) {
            return TenantUser::query()
                ->where('user_id', $user->id)
                ->where('tenant_id', $session->tenant_id)
                ->where('status', 'active')
                ->exists();
        }

        return false;
    }

    /**
     * Automatically generate the next round of Open Play matches across available courts.
     * Preserves all completed and currently in-progress matches.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function generateMatches(OpenPlaySession $session, User $actor, array $options = []): array
    {
        if (! $this->canManage($actor, $session)) {
            throw new AccessDeniedHttpException('You do not have permission to generate matches for this Open Play session.');
        }

        return DB::transaction(function () use ($session, $actor, $options): array {
            $locked = OpenPlaySession::query()->with(['courts'])->lockForUpdate()->findOrFail($session->id);

            if (empty($locked->slug)) {
                $locked->slug = Str::slug($locked->title).'-'.$locked->id;
            }
            if (isset($options['match_format']) && in_array($options['match_format'], self::FORMATS, true)) {
                $locked->match_format = (string) $options['match_format'];
            }
            if (isset($options['play_mode']) && in_array($options['play_mode'], ['singles', 'doubles'], true)) {
                $locked->play_mode = (string) $options['play_mode'];
            }

            $format = (string) ($locked->getAttributes()['match_format'] ?? 'random');
            $playMode = (string) ($locked->getAttributes()['play_mode'] ?? 'doubles');
            $playersPerMatch = $playMode === 'singles' ? 2 : 4;
            $teamSize = $playersPerMatch / 2;

            $courts = $this->resolveSessionCourts($locked, isset($options['court_limit']) ? (int) $options['court_limit'] : null);
            if ($courts === []) {
                throw new UnprocessableEntityHttpException('At least one court is required to generate Open Play matches.');
            }

            // Busy participants in ANY non-terminal match must NOT be double-booked
            $activeMatches = OpenPlayMatch::query()
                ->where('open_play_session_id', $locked->id)
                ->whereIn('status', [
                    'generated',
                    'reserved',
                    'called',
                    'court_assigned',
                    'scheduled',
                    'ready',
                    'in_progress',
                    'paused',
                    'awaiting_confirmation',
                ])
                ->get();

            $busyParticipantIds = $activeMatches
                ->flatMap(fn (OpenPlayMatch $m): array => array_merge((array) $m->team_a, (array) $m->team_b))
                ->map(fn ($id): int => (int) $id)
                ->unique()
                ->values()
                ->all();

            $busyCourtIds = $activeMatches->pluck('court_id')->filter()->map(fn ($id): int => (int) $id)->unique()->all();
            $freeCourts = array_values(array_filter($courts, fn (int $cid): bool => ! in_array($cid, $busyCourtIds, true)));

            // Only checked-in (or explicitly eligible) non-busy participants
            $eligible = OpenPlayParticipant::query()
                ->with(['user:id,name'])
                ->where('open_play_session_id', $locked->id)
                ->where(function ($q): void {
                    $q->where('status', 'checked_in')
                        ->orWhere('check_in_status', 'checked_in');
                })
                ->whereNotIn('id', $busyParticipantIds)
                ->orderBy('games_played')
                ->orderByRaw('CASE WHEN queue_position IS NULL THEN 999999 ELSE queue_position END ASC')
                ->orderBy('id')
                ->get();

            if ($eligible->count() < $playersPerMatch) {
                throw new UnprocessableEntityHttpException("At least {$playersPerMatch} checked-in available participants are required for {$playMode}.");
            }

            $nextRound = ((int) OpenPlayMatch::query()->where('open_play_session_id', $locked->id)->max('round_number')) + 1;
            $nextMatchNumber = ((int) OpenPlayMatch::query()->where('open_play_session_id', $locked->id)->max('match_number')) + 1;

            if ($format === 'round_robin') {
                $this->generateRoundRobinMatches($locked, $eligible, $courts, $playMode, $nextRound, $nextMatchNumber);
            } else {
                $targetCourts = $freeCourts !== [] ? $freeCourts : $courts;
                $maxMatchesThisRound = min(count($targetCourts), (int) floor($eligible->count() / $playersPerMatch));

                $groups = $this->pairParticipantsForFormat(
                    session: $locked,
                    eligible: $eligible,
                    format: $format,
                    playMode: $playMode,
                    matchCount: $maxMatchesThisRound,
                );

                foreach ($groups as $idx => [$teamA, $teamB]) {
                    $courtId = $targetCourts[$idx % count($targetCourts)];
                    $match = OpenPlayMatch::query()->create([
                        'open_play_session_id' => $locked->id,
                        'court_id' => $courtId,
                        'round_number' => $nextRound,
                        'match_number' => $nextMatchNumber++,
                        'court_tier' => $idx + 1,
                        'team_a' => $teamA,
                        'team_b' => $teamB,
                        'status' => 'ready',
                        'version' => 1,
                    ]);

                    $this->recordRotationHistory($locked->id, $teamA, $teamB);

                    OpenPlayParticipant::query()
                        ->whereIn('id', array_merge($teamA, $teamB))
                        ->update([
                            'queue_state' => 'playing',
                            'participant_state' => ParticipantState::Called->value,
                        ]);

                    // Keep v2 court allocations synchronized when the target court is available
                    $allocation = OpenPlayCourtAllocation::query()->firstOrCreate(
                        [
                            'open_play_session_id' => $locked->id,
                            'court_id' => $courtId,
                        ],
                        [
                            'status' => CourtAllocationStatus::Available->value,
                            'version' => 1,
                        ],
                    );

                    if ($allocation->current_match_id === null) {
                        $allocation->current_match_id = $match->id;
                        $allocation->status = CourtAllocationStatus::InPlay;
                        $allocation->assigned_at = now();
                        $allocation->save();
                    }
                }
            }

            $locked->queue_version = ((int) $locked->queue_version) + 1;
            $locked->version = ((int) ($locked->getAttributes()['version'] ?? 1)) + 1;
            $locked->save();

            MatchResultAudit::query()->create([
                'entity_type' => 'open_play_session',
                'entity_id' => $locked->id,
                'actor_id' => $actor->id,
                'action' => 'bracket_generated',
                'new_state' => [
                    'format' => $format,
                    'play_mode' => $playMode,
                    'round' => $nextRound,
                ],
            ]);

            return $this->buildPayload($locked->fresh(), includePrivate: true);
        });
    }

    /**
     * Record a completed Open Play match result and update player participation counts.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function submitResult(OpenPlaySession $session, OpenPlayMatch $match, User $actor, array $data): array
    {
        if (! $this->canManage($actor, $session)) {
            throw new AccessDeniedHttpException('Not authorized to record Open Play match results.');
        }

        if ((int) $match->open_play_session_id !== (int) $session->id) {
            throw new UnprocessableEntityHttpException('Match does not belong to this Open Play session.');
        }

        return DB::transaction(function () use ($session, $match, $actor, $data): array {
            $lockedMatch = OpenPlayMatch::query()->lockForUpdate()->findOrFail($match->id);
            $isCorrection = (bool) ($data['is_correction'] ?? false);

            if ($lockedMatch->status === MatchLifecycleStatus::Completed && ! $isCorrection) {
                throw new ConflictHttpException('This Open Play match is already completed.');
            }

            $winnerSide = (int) ($data['winner_side'] ?? -1);
            if (! in_array($winnerSide, [0, 1], true)) {
                throw new UnprocessableEntityHttpException('winner_side must be 0 (Team A) or 1 (Team B).');
            }

            $prev = [
                'status' => $lockedMatch->status,
                'score' => $lockedMatch->score,
                'winner_side' => $lockedMatch->winner_side,
            ];

            $newVersion = ((int) ($lockedMatch->getAttributes()['version'] ?? 1)) + 1;
            $lockedMatch->score = isset($data['score']) ? trim((string) $data['score']) : null;
            $lockedMatch->winner_side = $winnerSide;
            $lockedMatch->status = 'completed';
            $lockedMatch->ended_at = now();
            $lockedMatch->version = $newVersion;
            $lockedMatch->save();

            // Increment games_played once when first completing
            if ($prev['status'] !== MatchLifecycleStatus::Completed) {
                $participantIds = array_merge((array) $lockedMatch->team_a, (array) $lockedMatch->team_b);
                OpenPlayParticipant::query()
                    ->whereIn('id', $participantIds)
                    ->increment('games_played');

                // Return players to waiting line (order adjusted during rotate())
                $maxPos = (int) OpenPlayParticipant::query()
                    ->where('open_play_session_id', $session->id)
                    ->max('queue_position');

                foreach ($participantIds as $offset => $pid) {
                    OpenPlayParticipant::query()
                        ->where('id', (int) $pid)
                        ->update([
                            'queue_state' => 'waiting',
                            'queue_position' => $maxPos + $offset + 1,
                        ]);
                }
            }

            MatchResultAudit::query()->create([
                'entity_type' => 'open_play_match',
                'entity_id' => $lockedMatch->id,
                'actor_id' => $actor->id,
                'action' => $isCorrection ? 'score_corrected' : 'result_submitted',
                'previous_state' => $prev,
                'new_state' => [
                    'status' => 'completed',
                    'score' => $lockedMatch->score,
                    'winner_side' => $winnerSide,
                ],
            ]);

            $this->tracker->recordUpsert('open_play_match', $lockedMatch->id, $session->tenant_id, $actor->id, $newVersion, [
                'id' => (string) $lockedMatch->id,
                'session_id' => (string) $session->id,
                'status' => $lockedMatch->status,
                'score' => $lockedMatch->score,
                'winner_side' => $lockedMatch->winner_side,
                'version' => $newVersion,
            ]);

            return $this->buildPayload($session->fresh(), includePrivate: true);
        });
    }

    /**
     * Rotate players / advance next match based on session format (Winner Stays, King of the Court, Rotating).
     *
     * @return array<string, mixed>
     */
    public function rotateAfterMatch(OpenPlaySession $session, OpenPlayMatch $match, User $actor): array
    {
        if (! $this->canManage($actor, $session)) {
            throw new AccessDeniedHttpException('Not authorized to rotate Open Play courts.');
        }

        if ($match->status !== MatchLifecycleStatus::Completed || $match->winner_side === null) {
            throw new UnprocessableEntityHttpException('Complete the match result before rotating.');
        }

        return DB::transaction(function () use ($session, $match): array {
            $locked = OpenPlaySession::query()->with(['courts'])->lockForUpdate()->findOrFail($session->id);
            $format = (string) ($locked->getAttributes()['match_format'] ?? 'random');
            $playMode = (string) ($locked->getAttributes()['play_mode'] ?? 'doubles');
            $teamSize = $playMode === 'singles' ? 1 : 2;

            $winners = $match->winner_side === 0 ? (array) $match->team_a : (array) $match->team_b;
            $losers = $match->winner_side === 0 ? (array) $match->team_b : (array) $match->team_a;

            $busyIds = OpenPlayMatch::query()
                ->where('open_play_session_id', $locked->id)
                ->whereIn('status', ['scheduled', 'ready', 'in_progress'])
                ->get()
                ->flatMap(fn (OpenPlayMatch $m): array => array_merge((array) $m->team_a, (array) $m->team_b))
                ->map(fn ($id): int => (int) $id)
                ->unique()
                ->all();

            $waiting = OpenPlayParticipant::query()
                ->where('open_play_session_id', $locked->id)
                ->where(fn ($q) => $q->where('status', 'checked_in')->orWhere('check_in_status', 'checked_in'))
                ->whereNotIn('id', array_merge($busyIds, $winners, $losers))
                ->orderByRaw('CASE WHEN queue_position IS NULL THEN 999999 ELSE queue_position END ASC')
                ->orderBy('games_played')
                ->pluck('id')
                ->map(fn ($id): int => (int) $id)
                ->values()
                ->all();

            $nextRound = ((int) $match->round_number) + 1;
            $nextMatchNumber = ((int) OpenPlayMatch::query()->where('open_play_session_id', $locked->id)->max('match_number')) + 1;
            $courts = $this->resolveSessionCourts($locked);

            if ($format === 'winner_stays') {
                $challengers = count($waiting) >= $teamSize
                    ? array_slice($waiting, 0, $teamSize)
                    : array_slice(array_merge($waiting, $losers), 0, $teamSize);

                if (count($winners) === $teamSize && count($challengers) === $teamSize) {
                    $newMatch = OpenPlayMatch::query()->create([
                        'open_play_session_id' => $locked->id,
                        'court_id' => $match->court_id,
                        'round_number' => $nextRound,
                        'match_number' => $nextMatchNumber,
                        'court_tier' => $match->court_tier,
                        'team_a' => $winners,
                        'team_b' => $challengers,
                        'status' => 'ready',
                        'version' => 1,
                    ]);
                    $this->recordRotationHistory($locked->id, $winners, $challengers);
                    OpenPlayParticipant::query()->whereIn('id', array_merge($winners, $challengers))->update(['queue_state' => 'playing']);
                }
            } elseif ($format === 'king_of_the_court') {
                // Winners move up a tier (tier 1 is King Court); losers move down a tier
                $winnerTier = max(1, ((int) $match->court_tier) - 1);
                $targetCourtId = $courts[($winnerTier - 1) % max(1, count($courts))] ?? $match->court_id;
                $challengers = count($waiting) >= $teamSize
                    ? array_slice($waiting, 0, $teamSize)
                    : array_slice(array_merge($waiting, $losers), 0, $teamSize);

                if (count($winners) === $teamSize && count($challengers) === $teamSize) {
                    OpenPlayMatch::query()->create([
                        'open_play_session_id' => $locked->id,
                        'court_id' => $targetCourtId,
                        'round_number' => $nextRound,
                        'match_number' => $nextMatchNumber,
                        'court_tier' => $winnerTier,
                        'team_a' => $winners,
                        'team_b' => $challengers,
                        'status' => 'ready',
                        'version' => 1,
                    ]);
                    $this->recordRotationHistory($locked->id, $winners, $challengers);
                    OpenPlayParticipant::query()->whereIn('id', array_merge($winners, $challengers))->update(['queue_state' => 'playing']);
                }
            } else {
                // Rotating / Random: build next match from least-played available pool
                $pool = array_values(array_unique(array_merge($waiting, $losers, $winners)));
                if (count($pool) >= $teamSize * 2) {
                    $selected = array_slice($pool, 0, $teamSize * 2);
                    $teamA = array_slice($selected, 0, $teamSize);
                    $teamB = array_slice($selected, $teamSize, $teamSize);
                    OpenPlayMatch::query()->create([
                        'open_play_session_id' => $locked->id,
                        'court_id' => $match->court_id,
                        'round_number' => $nextRound,
                        'match_number' => $nextMatchNumber,
                        'court_tier' => $match->court_tier,
                        'team_a' => $teamA,
                        'team_b' => $teamB,
                        'status' => 'ready',
                        'version' => 1,
                    ]);
                    $this->recordRotationHistory($locked->id, $teamA, $teamB);
                    OpenPlayParticipant::query()->whereIn('id', $selected)->update(['queue_state' => 'playing']);
                }
            }

            $locked->queue_version = ((int) $locked->queue_version) + 1;
            $locked->save();

            return $this->buildPayload($locked->fresh(), includePrivate: true);
        });
    }

    /**
     * Publish or unpublish the Open Play live match board.
     *
     * @return array<string, mixed>
     */
    public function setPublication(OpenPlaySession $session, User $actor, bool $publish, ?string $visibility = null): array
    {
        if (! $this->canManage($actor, $session)) {
            throw new AccessDeniedHttpException('Not authorized to publish this Open Play scoreboard.');
        }

        if (empty($session->slug)) {
            $session->slug = Str::slug($session->title).'-'.$session->id;
        }

        if ($publish) {
            $targetVis = in_array($visibility, ['public', 'unlisted'], true) ? $visibility : 'public';
            $session->visibility = $targetVis;
            $session->published_at = $session->published_at ?? now();
            if (empty($session->share_token)) {
                $session->share_token = bin2hex(random_bytes(24));
            }
        } else {
            $session->visibility = 'private';
            $session->published_at = null;
        }

        $session->save();

        return $this->buildPayload($session->fresh(), includePrivate: true);
    }

    /**
     * Build the full or sanitized public Open Play match board payload.
     *
     * @return array<string, mixed>
     */
    public function buildPayload(OpenPlaySession $session, bool $includePrivate = false): array
    {
        $session->loadMissing(['tenant', 'courts']);

        $participants = OpenPlayParticipant::query()
            ->with(['user:id,name'])
            ->where('open_play_session_id', $session->id)
            ->orderByRaw('CASE WHEN queue_position IS NULL THEN 999999 ELSE queue_position END ASC')
            ->orderBy('id')
            ->get();

        $participantMap = $participants->keyBy('id');

        $matches = OpenPlayMatch::query()
            ->with(['court:id,name'])
            ->where('open_play_session_id', $session->id)
            ->orderBy('round_number')
            ->orderBy('court_tier')
            ->orderBy('match_number')
            ->get();

        $resolveTeam = static fn (array $ids): array => array_values(array_map(
            static function ($id) use ($participantMap): array {
                $p = $participantMap->get((int) $id);

                return [
                    'id' => (string) $id,
                    'name' => $p?->user?->name ?? "Player #{$id}",
                ];
            },
            $ids
        ));

        $publicBase = (string) config('brackets.public_url', 'http://localhost:5174');
        $slug = (string) ($session->getAttributes()['slug'] ?? (Str::slug($session->title).'-'.$session->id));
        $visibility = (string) ($session->getAttributes()['visibility'] ?? 'private');
        $shareToken = $session->getAttributes()['share_token'] ?? null;
        $publicUrl = "{$publicBase}/open-play/{$slug}/matches"
            .($visibility === 'unlisted' && $shareToken ? "?token={$shareToken}" : '');

        $standings = $this->computeOpenPlayStandings($participants, $matches);
        $lastUpdated = $matches->max('updated_at') ?? $session->updated_at;

        return [
            'session' => [
                'id' => (string) $session->id,
                'slug' => $slug,
                'title' => $session->title,
                'description' => $session->description,
                'match_format' => $session->getAttributes()['match_format'] ?? 'random',
                'play_mode' => $session->getAttributes()['play_mode'] ?? 'doubles',
                'status' => $session->status,
                'starts_at' => $session->starts_at?->toIso8601String(),
                'ends_at' => $session->ends_at?->toIso8601String(),
                'max_participants' => (int) $session->max_participants,
                'venue' => [
                    'id' => $session->tenant_id !== null ? (string) $session->tenant_id : null,
                    'name' => $session->tenant?->name ?? 'CourtFlex Venue',
                ],
                'courts' => $session->courts->map(fn ($c): array => [
                    'id' => (string) $c->id,
                    'name' => $c->name,
                ])->values()->all(),
                'visibility' => $visibility,
                'published_at' => $session->published_at?->toIso8601String(),
                'share_url' => $publicUrl,
                'share_token' => $includePrivate ? $shareToken : null,
                'queue_version' => (int) $session->queue_version,
            ],
            'waiting_queue' => $participants
                ->filter(fn (OpenPlayParticipant $p): bool => $p->queue_state === 'waiting' && ($p->status === 'checked_in' || $p->check_in_status === 'checked_in'))
                ->map(fn (OpenPlayParticipant $p): array => [
                    'id' => (string) $p->id,
                    'name' => $p->user?->name ?? 'Player',
                    'games_played' => (int) ($p->games_played ?? 0),
                    'queue_position' => $p->queue_position,
                ])->values()->all(),
            'participants_count' => $participants->count(),
            'matches' => $matches->map(fn (OpenPlayMatch $m): array => [
                'id' => (string) $m->id,
                'round' => (int) $m->round_number,
                'match_number' => (int) $m->match_number,
                'court_tier' => (int) $m->court_tier,
                'court' => $m->court ? ['id' => (string) $m->court->id, 'name' => $m->court->name] : null,
                'team_a' => $resolveTeam((array) $m->team_a),
                'team_b' => $resolveTeam((array) $m->team_b),
                'score' => $m->score,
                'winner_side' => $m->winner_side,
                'status' => $m->status,
                'version' => (int) ($m->getAttributes()['version'] ?? 1),
            ])->values()->all(),
            'standings' => $standings,
            'last_updated_at' => $lastUpdated ? Carbon::parse($lastUpdated)->toIso8601String() : now()->toIso8601String(),
        ];
    }

    /**
     * @return list<int>
     */
    private function resolveSessionCourts(OpenPlaySession $session, ?int $limit = null): array
    {
        $ids = $session->courts->pluck('id')->map(fn ($id): int => (int) $id)->values()->all();
        if ($ids === [] && $session->court_id !== null) {
            $ids = [(int) $session->court_id];
        }
        if ($limit !== null && $limit > 0) {
            return array_slice($ids, 0, $limit);
        }

        return $ids;
    }

    /**
     * @param  Collection<int, OpenPlayParticipant>  $eligible
     * @return list<array{0: list<int>, 1: list<int>}>
     */
    private function pairParticipantsForFormat(
        OpenPlaySession $session,
        Collection $eligible,
        string $format,
        string $playMode,
        int $matchCount,
    ): array {
        $ids = $eligible->pluck('id')->map(fn ($id): int => (int) $id)->values()->all();
        $teamSize = $playMode === 'singles' ? 1 : 2;
        $needed = $matchCount * $teamSize * 2;
        $pool = array_slice($ids, 0, $needed);

        if ($format === 'random') {
            shuffle($pool);
        }

        $history = OpenPlayRotationHistory::query()
            ->where('open_play_session_id', $session->id)
            ->get();

        $pairCost = function (int $a, int $b, string $type) use ($history): int {
            $lo = min($a, $b);
            $hi = max($a, $b);
            $row = $history->first(
                fn (OpenPlayRotationHistory $h): bool => $h->participant_a_id === $lo && $h->participant_b_id === $hi && $h->relation_type === $type
            );

            return $row ? (int) $row->times_played : 0;
        };

        $groups = [];
        for ($m = 0; $m < $matchCount; $m++) {
            $chunk = array_slice($pool, $m * ($teamSize * 2), $teamSize * 2);
            if ($teamSize === 1) {
                $groups[] = [[$chunk[0]], [$chunk[1]]];

                continue;
            }

            // For doubles (4 players), evaluate the 3 possible team splits to minimize repeats
            $splits = [
                [[$chunk[0], $chunk[1]], [$chunk[2], $chunk[3]]],
                [[$chunk[0], $chunk[2]], [$chunk[1], $chunk[3]]],
                [[$chunk[0], $chunk[3]], [$chunk[1], $chunk[2]]],
            ];

            if ($format === 'rotating_partners' || $format === 'rotating_opponents') {
                $bestSplit = $splits[0];
                $bestScore = PHP_INT_MAX;
                foreach ($splits as [$tA, $tB]) {
                    $cost = 0;
                    if ($format === 'rotating_partners') {
                        $cost += $pairCost($tA[0], $tA[1], 'partner') * 10 + $pairCost($tB[0], $tB[1], 'partner') * 10;
                    } else {
                        foreach ($tA as $a) {
                            foreach ($tB as $b) {
                                $cost += $pairCost($a, $b, 'opponent') * 10;
                            }
                        }
                    }
                    if ($cost < $bestScore) {
                        $bestScore = $cost;
                        $bestSplit = [$tA, $tB];
                    }
                }
                $groups[] = $bestSplit;
            } else {
                $groups[] = $splits[0];
            }
        }

        return $groups;
    }

    /**
     * @param  Collection<int, OpenPlayParticipant>  $eligible
     * @param  list<int>  $courts
     */
    private function generateRoundRobinMatches(
        OpenPlaySession $session,
        Collection $eligible,
        array $courts,
        string $playMode,
        int $startRound,
        int &$matchNumber,
    ): void {
        $ids = $eligible->pluck('id')->map(fn ($id): int => (int) $id)->values()->all();

        // Build teams (1 player each for singles, pairs for doubles)
        $teams = [];
        $step = $playMode === 'singles' ? 1 : 2;
        for ($i = 0; $i + $step <= count($ids); $i += $step) {
            $teams[] = array_slice($ids, $i, $step);
        }

        if (count($teams) < 2) {
            return;
        }

        $indices = range(0, count($teams) - 1);
        if (count($indices) % 2 === 1) {
            $indices[] = -1;
        }
        $n = count($indices);

        for ($r = 0; $r < $n - 1; $r++) {
            for ($i = 0; $i < $n / 2; $i++) {
                $a = $indices[$i];
                $b = $indices[$n - 1 - $i];
                if ($a === -1 || $b === -1) {
                    continue;
                }
                $courtId = $courts[($matchNumber - 1) % count($courts)];
                OpenPlayMatch::query()->create([
                    'open_play_session_id' => $session->id,
                    'court_id' => $courtId,
                    'round_number' => $startRound + $r,
                    'match_number' => $matchNumber++,
                    'court_tier' => ($i % count($courts)) + 1,
                    'team_a' => $teams[$a],
                    'team_b' => $teams[$b],
                    'status' => $r === 0 ? 'ready' : 'scheduled',
                    'version' => 1,
                ]);
                $this->recordRotationHistory($session->id, $teams[$a], $teams[$b]);
            }
            $last = array_pop($indices);
            array_splice($indices, 1, 0, [$last]);
        }
    }

    /**
     * @param  list<int>  $teamA
     * @param  list<int>  $teamB
     */
    private function recordRotationHistory(int $sessionId, array $teamA, array $teamB): void
    {
        $increment = static function (int $a, int $b, string $type) use ($sessionId): void {
            $lo = min($a, $b);
            $hi = max($a, $b);
            $row = OpenPlayRotationHistory::query()->firstOrNew([
                'open_play_session_id' => $sessionId,
                'participant_a_id' => $lo,
                'participant_b_id' => $hi,
                'relation_type' => $type,
            ]);
            $row->times_played = ((int) ($row->times_played ?? 0)) + 1;
            $row->save();
        };

        if (count($teamA) === 2) {
            $increment($teamA[0], $teamA[1], 'partner');
        }
        if (count($teamB) === 2) {
            $increment($teamB[0], $teamB[1], 'partner');
        }
        foreach ($teamA as $a) {
            foreach ($teamB as $b) {
                $increment($a, $b, 'opponent');
            }
        }
    }

    /**
     * @param  Collection<int, OpenPlayParticipant>  $participants
     * @param  Collection<int, OpenPlayMatch>  $matches
     * @return list<array<string, mixed>>
     */
    private function computeOpenPlayStandings(Collection $participants, Collection $matches): array
    {
        $stats = [];
        foreach ($participants as $p) {
            $stats[(int) $p->id] = [
                'participant_id' => (string) $p->id,
                'name' => $p->user?->name ?? 'Player',
                'played' => 0,
                'wins' => 0,
                'losses' => 0,
            ];
        }

        foreach ($matches as $m) {
            if ($m->status !== 'completed' || $m->winner_side === null) {
                continue;
            }
            $winners = $m->winner_side === 0 ? (array) $m->team_a : (array) $m->team_b;
            $losers = $m->winner_side === 0 ? (array) $m->team_b : (array) $m->team_a;

            foreach ($winners as $id) {
                if (isset($stats[(int) $id])) {
                    $stats[(int) $id]['played']++;
                    $stats[(int) $id]['wins']++;
                }
            }
            foreach ($losers as $id) {
                if (isset($stats[(int) $id])) {
                    $stats[(int) $id]['played']++;
                    $stats[(int) $id]['losses']++;
                }
            }
        }

        $rows = array_values($stats);
        usort($rows, static fn (array $a, array $b): int => ($b['wins'] <=> $a['wins']) ?: ($a['losses'] <=> $b['losses']));

        return $rows;
    }
}
