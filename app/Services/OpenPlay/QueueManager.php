<?php

namespace App\Services\OpenPlay;

use App\Enums\ParticipantState;
use App\Models\OpenPlayGroup;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlayRotationHistory;
use App\Models\OpenPlaySession;
use App\Support\OpenPlay\ParticipantMetrics;
use App\Support\OpenPlay\StandingsTally;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Manages the persistent player queue for Open Play sessions.
 *
 * All queue operations write to the database — the queue is never held exclusively in memory.
 */
class QueueManager
{
    public function __construct(
        private readonly FairnessCalculator $calculator,
    ) {}

    /**
     * Move a checked-in participant into the waiting queue.
     */
    public function enqueue(OpenPlayParticipant $participant): void
    {
        $participant->transitionTo(ParticipantState::Waiting);
        $participant->queue_since = Carbon::now();
        $participant->save();

        $this->recalculateScore($participant);
        $this->bumpVersion($this->sessionFor($participant));
    }

    /**
     * Remove participants from the queue by marking them as reserved for a match.
     *
     * @param  Collection<int, OpenPlayParticipant>  $participants
     */
    public function reserveForMatch(Collection $participants): void
    {
        foreach ($participants as $participant) {
            $participant->transitionTo(ParticipantState::Reserved);
        }
    }

    /**
     * Return participants to the queue after a completed match.
     *
     * @param  Collection<int, OpenPlayParticipant>  $participants
     * @param  array<int, int>  $partnerCounts  Map of participant_id => new partner count
     * @param  array<int, int>  $opponentCounts  Map of participant_id => new opponent count
     */
    public function requeue(
        Collection $participants,
        array $partnerCounts = [],
        array $opponentCounts = [],
    ): void {
        $first = $participants->first();
        $session = $first === null ? null : $this->sessionFor($first);
        $minRestMinutes = (int) ($session?->min_rest_minutes ?? 0);

        DB::transaction(function () use ($participants, $partnerCounts, $opponentCounts, $minRestMinutes): void {
            $now = Carbon::now();
            foreach ($participants as $participant) {
                $participant->games_played = (int) $participant->games_played + 1;
                $participant->consecutive_games = (int) ($participant->consecutive_games ?? 0) + 1;
                $participant->last_played_at = $now;
                $participant->queue_since = $now;
                $participant->consecutive_sits = 0;

                if ($minRestMinutes > 0) {
                    $participant->rest_until = $now->copy()->addMinutes($minRestMinutes);
                }

                if (isset($partnerCounts[$participant->id])) {
                    $participant->unique_partners_count = $partnerCounts[$participant->id];
                }

                if (isset($opponentCounts[$participant->id])) {
                    $participant->unique_opponents_count = $opponentCounts[$participant->id];
                }

                $participant->transitionTo(ParticipantState::Waiting);
            }
        });

        // Recalculate scores for all waiting participants since relative metrics changed
        if ($session !== null) {
            $this->recalculateAllScores($session);
            $this->bumpVersion($session);
        }
    }

    /**
     * Move a waiting participant one place ahead in the ranked queue.
     */
    public function moveUp(OpenPlaySession $session, OpenPlayParticipant $participant): void
    {
        if ($participant->participant_state !== ParticipantState::Waiting) {
            throw new \RuntimeException('Only players waiting in the queue can be moved up.');
        }

        DB::transaction(function () use ($session, $participant): void {
            $group = $participant->open_play_group_id === null
                ? null
                : OpenPlayGroup::query()->find($participant->open_play_group_id);
            $ranked = $this->rankQueue($session, $group)->values();
            $index = $ranked->search(fn (OpenPlayParticipant $p): bool => (int) $p->id === (int) $participant->id);

            if ($index === false || $index === 0) {
                return;
            }

            /** @var OpenPlayParticipant $ahead */
            $ahead = $ranked[$index - 1];
            $aheadSince = $ahead->queue_since ?? Carbon::now();

            $locked = OpenPlayParticipant::query()->lockForUpdate()->findOrFail($participant->id);
            $locked->fairness_score = round(max((float) $locked->fairness_score, (float) $ahead->fairness_score) + 0.0001, 4);
            $locked->queue_since = $aheadSince->copy()->subSecond();
            $locked->save();

            $this->syncQueuePositions($session);
            $this->bumpVersion($session);
        });
    }

    /**
     * Mark a participant as resting (temporarily out of the queue).
     */
    public function setResting(OpenPlayParticipant $participant): void
    {
        $participant->transitionTo(ParticipantState::Resting);
        $participant->consecutive_sits = (int) $participant->consecutive_sits + 1;
        $participant->save();

        $this->bumpVersion($this->sessionFor($participant));
    }

    /**
     * Return a resting participant to the waiting queue.
     */
    public function returnFromRest(OpenPlayParticipant $participant): void
    {
        $participant->transitionTo(ParticipantState::Waiting);
        $participant->queue_since = Carbon::now();
        $participant->save();

        $this->recalculateScore($participant);
        $this->bumpVersion($this->sessionFor($participant));
    }

    /**
     * Withdraw a participant from the session.
     */
    public function withdraw(OpenPlayParticipant $participant, ?int $actorId = null): void
    {
        $participant->transitionTo(ParticipantState::Withdrawn, $actorId);
        $this->bumpVersion($this->sessionFor($participant));
    }

    /**
     * Expire a reservation and return the participant to the queue.
     */
    public function expireReservation(OpenPlayParticipant $participant): void
    {
        $participant->transitionTo(ParticipantState::Waiting);
        $participant->queue_since ??= Carbon::now();
        $participant->save();

        $this->recalculateScore($participant);
    }

    /**
     * Write the state column for participants that only have legacy status and
     * queue_state values. Older check-in paths left participant_state null.
     */
    public function syncLegacyStates(OpenPlaySession $session): void
    {
        $participants = $session->participants()
            ->whereNull('participant_state')
            ->get();

        foreach ($participants as $participant) {
            $state = $participant->participant_state;

            if ($state instanceof ParticipantState) {
                $participant->setAttribute('participant_state', $state->value);
                $participant->save();
            }
        }
    }

    /**
     * Get the ranked queue of eligible waiting participants.
     *
     * The order follows the session standings: players with the fewest games
     * play first, and among them the best record plays first, so the leaders
     * meet each other in the next round.
     *
     * A session with skill groups has one line per group. Without a group given,
     * the lines come one after the other, and players in no group are left out.
     *
     * @return Collection<int, OpenPlayParticipant>
     */
    public function rankQueue(OpenPlaySession $session, ?OpenPlayGroup $group = null): Collection
    {
        if ($group === null) {
            $groups = $session->groups()->orderBy('sort_order')->orderBy('id')->get();

            if ($groups->isNotEmpty()) {
                return $groups->flatMap(fn (OpenPlayGroup $one): Collection => $this->rankQueue($session, $one))->values();
            }
        }

        $this->syncLegacyStates($session);

        $maxQualGames = $group?->games_per_player ?? $session->max_qualifying_games;
        $maxConsecutive = $session->max_consecutive_games;

        $ranked = $session->participants()
            ->when($group !== null, fn ($query) => $query->where('open_play_group_id', $group->id))
            ->where('participant_state', ParticipantState::Waiting->value)
            ->orderByDesc('fairness_score')
            ->orderBy('queue_since')
            ->orderBy('id')
            ->get()
            ->filter(function (OpenPlayParticipant $p) use ($maxQualGames): bool {
                // Exclude players who already completed the configured max qualifying games.
                if ($maxQualGames !== null && $maxQualGames > 0 && (int) $p->games_played >= $maxQualGames) {
                    return false;
                }

                // Exclude players serving a mandatory rest window.
                if ($p->rest_until !== null && $p->rest_until->isFuture()) {
                    return false;
                }

                return true;
            })
            ->values();

        // Enforce max_consecutive_games when enough non-consecutive players are available;
        // if excluding them would stall matchmaking, fall back cleanly so courts don't deadlock.
        if ($maxConsecutive !== null && $maxConsecutive > 0) {
            $needed = ($session->play_mode ?? 'doubles') === 'singles' ? 2 : 4;
            $fresh = $ranked->filter(
                fn (OpenPlayParticipant $p): bool => (int) ($p->consecutive_games ?? 0) < $maxConsecutive
            )->values();

            // Fixed partners need two whole pairs, not just four players.
            $isEnough = FixedPairs::applies($session)
                ? count(FixedPairs::inLine($session, $fresh)) >= 2
                : $fresh->count() >= $needed;

            if ($isEnough) {
                $ranked = $fresh;
            }
        }

        return $this->orderByStandings($session, $ranked);
    }

    /**
     * Order the waiting queue for the next round.
     *
     * @param  Collection<int, OpenPlayParticipant>  $ranked  Fairness order.
     * @return Collection<int, OpenPlayParticipant>
     */
    private function orderByStandings(OpenPlaySession $session, Collection $ranked): Collection
    {
        if ($ranked->isEmpty() || $this->queueOrder($session) === 'fairness') {
            return $ranked;
        }

        // Nobody has played yet: standings add nothing to the fairness order.
        if ((int) $ranked->max('games_played') === 0) {
            return $ranked;
        }

        $tally = StandingsTally::forSession($session);

        return $ranked->values()
            ->map(function (OpenPlayParticipant $participant, int $index) use ($tally): array {
                $id = (int) $participant->id;

                return [
                    'participant' => $participant,
                    'sort' => [
                        (int) $participant->games_played,
                        -($tally['wins'][$id] ?? 0),
                        $tally['losses'][$id] ?? 0,
                        $index,
                    ],
                ];
            })
            ->sort(fn (array $a, array $b): int => $a['sort'] <=> $b['sort'])
            ->pluck('participant')
            ->values();
    }

    /**
     * How the session orders its queue: standings (default) or fairness.
     */
    private function queueOrder(OpenPlaySession $session): string
    {
        $config = $session->queue_config;

        if (is_string($config)) {
            $config = json_decode($config, true);
        }

        $order = is_array($config) ? ($config['queue_order'] ?? null) : null;

        return $order === 'fairness' ? 'fairness' : 'standings';
    }

    /**
     * Persist the ranked position for each waiting participant so the queue
     * board and the selection engine agree on the order.
     *
     * @return Collection<int, OpenPlayParticipant>
     */
    public function syncQueuePositions(OpenPlaySession $session): Collection
    {
        $ranked = $this->rankQueue($session);

        $places = [];

        foreach ($ranked as $participant) {
            $line = (int) $participant->open_play_group_id;
            $position = $places[$line] = ($places[$line] ?? 0) + 1;

            if ((int) $participant->queue_position !== $position) {
                $participant->queue_position = $position;
                $participant->save();
            }
        }

        return $ranked;
    }

    /**
     * Get the count of eligible waiting participants.
     */
    public function waitingCount(OpenPlaySession $session): int
    {
        return $session->participants()
            ->where('participant_state', ParticipantState::Waiting->value)
            ->count();
    }

    /**
     * Recalculate fairness scores for all waiting participants in a session.
     */
    public function recalculateAllScores(OpenPlaySession $session): void
    {
        $waiting = $session->participants()
            ->where('participant_state', ParticipantState::Waiting->value)
            ->get();

        if ($waiting->isEmpty()) {
            return;
        }

        $sessionContext = $this->buildSessionContext($session, $waiting);

        foreach ($waiting as $participant) {
            $metrics = $this->buildMetrics($participant, $sessionContext);
            $score = $this->calculator->calculate(
                $this->getWeights($session),
                $metrics,
                $sessionContext['maxWaitSeconds'],
                $sessionContext['maxGamesPlayed'],
                $sessionContext['avgWaitSeconds'],
            );

            $participant->fairness_score = $score;
            $participant->save();
        }
    }

    /**
     * Recalculate the fairness score for a single participant.
     */
    public function recalculateScore(OpenPlayParticipant $participant): void
    {
        $session = $this->sessionFor($participant);
        $waiting = $session->participants()
            ->where('participant_state', ParticipantState::Waiting->value)
            ->get();

        $sessionContext = $this->buildSessionContext($session, $waiting);
        $metrics = $this->buildMetrics($participant, $sessionContext);

        $participant->fairness_score = $this->calculator->calculate(
            $this->getWeights($session),
            $metrics,
            $sessionContext['maxWaitSeconds'],
            $sessionContext['maxGamesPlayed'],
            $sessionContext['avgWaitSeconds'],
        );
        $participant->save();
    }

    /**
     * Increment the session's queue version for optimistic concurrency.
     */
    public function bumpVersion(OpenPlaySession $session): void
    {
        $session->increment('queue_version');
    }

    /**
     * Resolve the session for a participant without triggering lazy-loading violations.
     *
     * Participants are frequently loaded from queries that do not eager-load the
     * session relation, and lazy loading is disabled outside production.
     */
    private function sessionFor(OpenPlayParticipant $participant): OpenPlaySession
    {
        if ($participant->relationLoaded('session')) {
            /** @var OpenPlaySession $session */
            $session = $participant->getRelation('session');

            return $session;
        }

        /** @var OpenPlaySession $session */
        $session = OpenPlaySession::query()->findOrFail($participant->open_play_session_id);

        $participant->setRelation('session', $session);

        return $session;
    }

    /**
     * Get the partner/opponent pair counts for participants from rotation history.
     *
     * @param  list<int>  $participantIds
     * @return array{partners: array<int, int>, opponents: array<int, int>}
     */
    public function getPairCounts(OpenPlaySession $session, array $participantIds): array
    {
        $history = OpenPlayRotationHistory::query()
            ->where('open_play_session_id', $session->id)
            ->where(function ($q) use ($participantIds): void {
                $q->whereIn('participant_a_id', $participantIds)
                    ->orWhereIn('participant_b_id', $participantIds);
            })
            ->get();

        $partners = [];
        $opponents = [];

        foreach ($participantIds as $pid) {
            $partners[$pid] = $history
                ->where('relation_type', 'partner')
                ->filter(fn ($h) => (int) $h->participant_a_id === $pid || (int) $h->participant_b_id === $pid)
                ->count();
            $opponents[$pid] = $history
                ->where('relation_type', 'opponent')
                ->filter(fn ($h) => (int) $h->participant_a_id === $pid || (int) $h->participant_b_id === $pid)
                ->count();
        }

        return ['partners' => $partners, 'opponents' => $opponents];
    }

    /**
     * @return array<string, float>
     */
    private function getWeights(OpenPlaySession $session): array
    {
        $config = $session->queue_config;

        if (is_string($config)) {
            $config = json_decode($config, true);
        }

        return is_array($config) && isset($config['weights'])
            ? array_merge(FairnessCalculator::DEFAULT_WEIGHTS, $config['weights'])
            : FairnessCalculator::DEFAULT_WEIGHTS;
    }

    /**
     * Build session-level context for fairness calculations.
     *
     * @param  Collection<int, OpenPlayParticipant>  $waiting
     * @return array{maxWaitSeconds: int, maxGamesPlayed: int, avgWaitSeconds: float, totalParticipants: int, avgRating: float|null}
     */
    private function buildSessionContext(OpenPlaySession $session, Collection $waiting): array
    {
        $now = Carbon::now();

        $waitSeconds = $waiting->map(function (OpenPlayParticipant $p) use ($now): int {
            $since = $p->queue_since ?? $p->created_at ?? $now;

            return max(0, $now->diffInSeconds($since));
        });

        $allParticipants = $session->participants()
            ->whereIn('participant_state', [
                ParticipantState::Waiting->value,
                ParticipantState::Playing->value,
                ParticipantState::Resting->value,
                ParticipantState::Reserved->value,
                ParticipantState::Called->value,
                ParticipantState::OnCourt->value,
            ])
            ->count();

        return [
            'maxWaitSeconds' => $waitSeconds->max() ?: 0,
            'maxGamesPlayed' => $waiting->max('games_played') ?: 0,
            'avgWaitSeconds' => $waitSeconds->avg() ?: 0.0,
            'totalParticipants' => max(1, $allParticipants),
            'avgRating' => null, // Will be populated when rating integration exists
        ];
    }

    /**
     * Build metrics for a single participant.
     *
     * @param  array{maxWaitSeconds: int, maxGamesPlayed: int, avgWaitSeconds: float, totalParticipants: int, avgRating: float|null}  $context
     */
    private function buildMetrics(OpenPlayParticipant $participant, array $context): ParticipantMetrics
    {
        $now = Carbon::now();
        $since = $participant->queue_since ?? $participant->created_at ?? $now;
        $waitingSeconds = max(0, $now->diffInSeconds($since));

        // For doubles, each player can partner with (n-1) others and oppose (n-1) others
        $possiblePartners = max(1, $context['totalParticipants'] - 1);
        $possibleOpponents = max(1, $context['totalParticipants'] - 1);

        return new ParticipantMetrics(
            waitingSeconds: $waitingSeconds,
            gamesPlayed: (int) $participant->games_played,
            uniquePartners: (int) $participant->unique_partners_count,
            totalPossiblePartners: $possiblePartners,
            uniqueOpponents: (int) $participant->unique_opponents_count,
            totalPossibleOpponents: $possibleOpponents,
            skillRating: null, // Will be populated when rating integration exists
            sessionAvgRating: $context['avgRating'],
        );
    }
}
