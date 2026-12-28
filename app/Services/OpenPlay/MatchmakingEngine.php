<?php

namespace App\Services\OpenPlay;

use App\Contracts\OpenPlay\MatchmakingStrategy;
use App\Enums\MatchLifecycleStatus;
use App\Enums\ParticipantState;
use App\Enums\RotationStrategy;
use App\Events\OpenPlay\MatchGenerated;
use App\Events\OpenPlay\ParticipantCalled;
use App\Events\OpenPlay\QueueUpdated;
use App\Models\OpenPlayGroup;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Services\OpenPlay\Strategies\FairQueueStrategy;
use App\Services\OpenPlay\Strategies\FifoStrategy;
use App\Services\OpenPlay\Strategies\KingOfCourtStrategy;
use App\Services\OpenPlay\Strategies\RandomStrategy;
use App\Services\OpenPlay\Strategies\RoundRobinStrategy;
use App\Services\OpenPlay\Strategies\SkillBasedStrategy;
use App\Services\OpenPlay\Strategies\WinnersStayStrategy;
use App\Services\OpenPlay\Strategies\WinnersVsWinnersStrategy;
use App\Support\OpenPlay\Matchup;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Orchestrates the matchmaking process for Open Play sessions.
 *
 * Resolves the correct strategy based on session configuration, generates candidate
 * matchups, and manages the reservation lifecycle.
 */
class MatchmakingEngine
{
    public function __construct(
        private readonly QueueManager $queueManager,
    ) {}

    /**
     * Generate matchups for available courts in a session.
     *
     * @return Collection<int, Matchup>
     */
    public function generateMatchups(OpenPlaySession $session, int $availableCourts, ?OpenPlayGroup $group = null): Collection
    {
        if ($availableCourts <= 0) {
            return collect();
        }

        $rankedQueue = $this->queueManager->rankQueue($session, $group);

        $strategy = $this->resolveStrategy($session, $group);

        return $strategy->generateMatchups($session, $rankedQueue, $availableCourts, $group);
    }

    /**
     * Reserve a matchup by creating an OpenPlayMatch and marking participants as Reserved.
     */
    public function reserveMatchup(OpenPlaySession $session, Matchup $matchup, ?int $courtId = null, ?int $groupId = null): OpenPlayMatch
    {
        $match = DB::transaction(function () use ($session, $matchup, $courtId, $groupId): OpenPlayMatch {
            // Verify all players are still eligible
            $allIds = $matchup->allPlayerIds();
            $participants = OpenPlayParticipant::query()
                ->where('open_play_session_id', $session->id)
                ->whereIn('id', $allIds)
                ->lockForUpdate()
                ->get();

            $ineligible = $participants->filter(
                fn (OpenPlayParticipant $p) => $p->participant_state !== ParticipantState::Waiting
            );

            if ($ineligible->isNotEmpty()) {
                $names = $ineligible->pluck('id')->implode(', ');
                throw new \RuntimeException("{$names} can't be put in a match right now. They may be playing, resting or gone.");
            }

            // Determine next match number
            $maxMatch = OpenPlayMatch::query()
                ->where('open_play_session_id', $session->id)
                ->max('match_number') ?? 0;

            // Determine round number
            $currentRound = OpenPlayMatch::query()
                ->where('open_play_session_id', $session->id)
                ->max('round_number') ?? 1;

            $created = OpenPlayMatch::query()->create([
                'open_play_session_id' => $session->id,
                'open_play_group_id' => $groupId,
                'court_id' => $courtId,
                'round_number' => $currentRound,
                'match_number' => $maxMatch + 1,
                'team_a' => $matchup->teamA,
                'team_b' => $matchup->teamB,
                'status' => MatchLifecycleStatus::Generated->value,
                'version' => 1,
            ]);

            // Reserve participants
            $this->queueManager->reserveForMatch($participants);

            $this->queueManager->bumpVersion($session);

            return $created;
        });

        $sessionId = $session->id;
        $matchId = $match->id;
        $teamA = $matchup->teamA;
        $teamB = $matchup->teamB;
        $warnings = $matchup->warnings;
        $queueVersion = (int) $session->fresh()->queue_version;
        $waitingCount = $this->queueManager->waitingCount($session);

        DB::afterCommit(function () use ($sessionId, $matchId, $teamA, $teamB, $courtId, $warnings, $queueVersion, $waitingCount): void {
            MatchGenerated::dispatch($sessionId, $matchId, $teamA, $teamB, $courtId, $warnings);
            QueueUpdated::dispatch($sessionId, $queueVersion, $waitingCount);
        });

        return $match;
    }

    /**
     * Confirm a reservation by transitioning the match to Called state.
     */
    public function confirmReservation(OpenPlayMatch $match): void
    {
        $match->transitionThroughTo(MatchLifecycleStatus::Called);
        $match->called_at = now();
        $match->save();

        // Transition participants to Called and notify them
        $allIds = $match->allPlayerIds();
        $participants = OpenPlayParticipant::query()
            ->where('open_play_session_id', $match->open_play_session_id)
            ->whereIn('id', $allIds)
            ->where('participant_state', ParticipantState::Reserved->value)
            ->get();

        $pendingEvents = [];

        foreach ($participants as $participant) {
            $participant->transitionTo(ParticipantState::Called);

            // A guest has no phone to tell. The host calls them by name.
            if ($participant->isGuest()) {
                continue;
            }

            $pendingEvents[] = [
                'sessionId' => $match->open_play_session_id,
                'userId' => (int) $participant->user_id,
                'matchId' => $match->id,
                'courtId' => $match->court_id,
            ];
        }

        DB::afterCommit(function () use ($pendingEvents): void {
            foreach ($pendingEvents as $event) {
                ParticipantCalled::dispatch(
                    $event['sessionId'],
                    $event['userId'],
                    $event['matchId'],
                    $event['courtId'],
                );
            }
        });
    }

    /**
     * Expire a reservation and return participants to the queue.
     */
    public function expireReservation(OpenPlayMatch $match): void
    {
        DB::transaction(function () use ($match): void {
            $match->transitionTo(MatchLifecycleStatus::Cancelled);

            $allIds = $match->allPlayerIds();
            $participants = OpenPlayParticipant::query()
                ->where('open_play_session_id', $match->open_play_session_id)
                ->whereIn('id', $allIds)
                ->whereIn('participant_state', [
                    ParticipantState::Reserved->value,
                    ParticipantState::Called->value,
                ])
                ->get();

            foreach ($participants as $participant) {
                $this->queueManager->expireReservation($participant);
            }

            $session = $match->session;
            $this->queueManager->bumpVersion($session);
        });
    }

    /**
     * Create a Semi-Automatic recommendation (status = Proposed) without calling players yet.
     */
    public function proposeMatchup(OpenPlaySession $session, Matchup $matchup, ?int $courtId = null, ?int $groupId = null): OpenPlayMatch
    {
        return DB::transaction(function () use ($session, $matchup, $courtId, $groupId): OpenPlayMatch {
            $allIds = $matchup->allPlayerIds();
            $participants = OpenPlayParticipant::query()
                ->where('open_play_session_id', $session->id)
                ->whereIn('id', $allIds)
                ->lockForUpdate()
                ->get();

            $ineligible = $participants->filter(
                fn (OpenPlayParticipant $p) => $p->participant_state !== ParticipantState::Waiting
            );

            if ($ineligible->isNotEmpty()) {
                $names = $ineligible->pluck('id')->implode(', ');
                throw new \RuntimeException("{$names} can't be put in a match right now. They may be playing, resting or gone.");
            }

            $maxMatch = OpenPlayMatch::query()
                ->where('open_play_session_id', $session->id)
                ->max('match_number') ?? 0;

            $currentRound = OpenPlayMatch::query()
                ->where('open_play_session_id', $session->id)
                ->max('round_number') ?? 1;

            $created = OpenPlayMatch::query()->create([
                'open_play_session_id' => $session->id,
                'open_play_group_id' => $groupId,
                'court_id' => $courtId,
                'round_number' => $currentRound,
                'stage' => 'qualifying',
                'match_number' => $maxMatch + 1,
                'team_a' => $matchup->teamA,
                'team_b' => $matchup->teamB,
                'status' => MatchLifecycleStatus::Proposed->value,
                'proposed_at' => now(),
                'version' => 1,
            ]);

            $this->queueManager->reserveForMatch($participants);
            $this->queueManager->bumpVersion($session);

            return $created;
        });
    }

    /**
     * Dismiss a Semi-Automatic proposal and return its reserved participants to the waiting queue.
     */
    public function dismissProposal(OpenPlayMatch $match): void
    {
        if ($match->status !== MatchLifecycleStatus::Proposed) {
            throw new \RuntimeException('This suggested match was already handled. Refresh to see the latest list.');
        }

        $this->expireReservation($match);
    }

    /**
     * Resolve the matchmaking strategy for a session.
     */
    public function resolveStrategy(OpenPlaySession $session, ?OpenPlayGroup $group = null): MatchmakingStrategy
    {
        $rotation = $group?->rotationStrategy($session) ?? $session->rotationStrategy();

        return match ($rotation) {
            RotationStrategy::FairQueue => new FairQueueStrategy,
            RotationStrategy::Fifo => new FifoStrategy,
            RotationStrategy::Random => new RandomStrategy,
            RotationStrategy::WinnersStay => new WinnersStayStrategy,
            RotationStrategy::WinnersVsWinners => new WinnersVsWinnersStrategy,
            RotationStrategy::KingOfCourt => new KingOfCourtStrategy,
            RotationStrategy::RoundRobin => new RoundRobinStrategy,
            RotationStrategy::SkillBased => new SkillBasedStrategy,
        };
    }
}
