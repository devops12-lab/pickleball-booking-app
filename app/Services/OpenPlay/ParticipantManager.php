<?php

namespace App\Services\OpenPlay;

use App\Enums\ParticipantState;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Models\User;
use App\Support\OpenPlay\RetriesTransactions;
use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * Manages participant registration, check-in, and state transitions.
 *
 * Extracted from the monolithic OpenPlayController to provide focused
 * participant lifecycle management.
 */
class ParticipantManager
{
    use RetriesTransactions;

    public function __construct(
        private readonly QueueManager $queueManager,
        private readonly ?AutoPlanner $autoPlanner = null,
    ) {}

    private function autoPlanner(): AutoPlanner
    {
        return $this->autoPlanner ?? app(AutoPlanner::class);
    }

    /**
     * Register a user as a participant in a session.
     *
     * @return OpenPlayParticipant The created participant.
     *
     * @throws RuntimeException When registration is not allowed.
     */
    public function register(
        OpenPlaySession $session,
        User $user,
        bool $isMember = false,
        ?float $feeDue = null,
    ): OpenPlayParticipant {
        if (! $session->status->acceptsRegistrations()) {
            throw new RuntimeException('Session is not accepting registrations.');
        }

        // Check if already registered
        $existing = $session->participants()
            ->where('user_id', $user->id)
            ->whereNotIn('status', ['cancelled'])
            ->first();

        if ($existing !== null) {
            throw new RuntimeException('User is already registered for this session.');
        }

        // Check capacity inside a transaction with a row lock so concurrent
        // registrations cannot overbook the session.
        $fee = $feeDue ?? ($isMember ? (float) $session->member_fee : (float) $session->fee);

        return $this->transaction(function () use ($session, $user, $isMember, $fee): OpenPlayParticipant {
            OpenPlaySession::query()->lockForUpdate()->find($session->id);

            $isWaitlisted = ! $this->hasCapacity($session);
            $participant = OpenPlayParticipant::query()->create([
                'open_play_session_id' => $session->id,
                'user_id' => $user->id,
                'status' => $isWaitlisted ? 'waitlisted' : 'registered',
                'participant_state' => $isWaitlisted
                    ? ParticipantState::Waitlisted->value
                    : ParticipantState::Registered->value,
                'is_member' => $isMember,
                'fee_due' => $fee,
                'fee_status' => $fee > 0 ? 'unpaid' : 'free',
                'waitlist_position' => $isWaitlisted
                    ? $this->nextWaitlistPosition($session)
                    : null,
            ]);

            return $participant;
        });
    }

    /**
     * Check in a registered participant, adding them to the queue.
     */
    public function checkIn(OpenPlayParticipant $participant, int $actorId): void
    {
        $session = $participant->session;

        if (! $session->status->acceptsCheckIn()) {
            throw new RuntimeException('Session is not accepting check-ins.');
        }

        $currentState = $participant->participant_state ?? ParticipantState::Registered;

        if ($currentState !== ParticipantState::Registered) {
            throw new RuntimeException("Cannot check in from {$currentState->label()} state.");
        }

        $this->transaction(function () use ($participant, $actorId): void {
            $participant->transitionTo(ParticipantState::CheckedIn, $actorId);
            $participant->checked_in_at = Carbon::now();
            $participant->save();

            // If session is in progress, automatically move to waiting queue
            if ($participant->session->status->isActive()) {
                $this->queueManager->enqueue($participant);
            }
        });

        if ($session->fresh()->status->acceptsMatchmaking()) {
            $this->autoPlanner()->plan($session->fresh());
        }
    }

    /**
     * Undo a check-in, returning participant to registered state.
     */
    public function undoCheckIn(OpenPlayParticipant $participant, int $actorId): void
    {
        $currentState = $participant->participant_state ?? ParticipantState::CheckedIn;

        if ($currentState !== ParticipantState::CheckedIn && $currentState !== ParticipantState::Waiting) {
            throw new RuntimeException("Cannot undo check-in from {$currentState->label()} state.");
        }

        $participant->transitionTo(ParticipantState::Registered, $actorId);
        $participant->checked_in_at = null;
        $participant->queue_state = null;
        $participant->queue_position = null;
        $participant->queue_since = null;
        $participant->save();
    }

    /**
     * Mark a participant as resting (temporarily out of the queue).
     */
    public function rest(OpenPlayParticipant $participant, int $actorId): void
    {
        $this->queueManager->setResting($participant);
    }

    /**
     * Return a resting participant to the waiting queue.
     */
    public function returnFromRest(OpenPlayParticipant $participant, int $actorId): void
    {
        $this->queueManager->returnFromRest($participant);

        $session = $participant->session;
        if ($session !== null && $session->status->acceptsMatchmaking()) {
            $this->autoPlanner()->plan($session);
        }
    }

    /**
     * Withdraw a participant from the session.
     */
    public function withdraw(OpenPlayParticipant $participant, int $actorId): void
    {
        $this->queueManager->withdraw($participant, $actorId);

        // Promote from waitlist if applicable
        $this->promoteFromWaitlist($participant->session);
    }

    /**
     * Remove a participant (organizer action).
     */
    public function remove(OpenPlayParticipant $participant, int $actorId): void
    {
        $this->withdraw($participant, $actorId);
    }

    /**
     * Mark a participant as no-show.
     */
    public function markNoShow(OpenPlayParticipant $participant, int $actorId): void
    {
        $participant->transitionTo(ParticipantState::Withdrawn, $actorId, 'no_show');
        $participant->status = 'no_show';
        $participant->save();

        $this->promoteFromWaitlist($participant->session);
    }

    /**
     * Promote the next waitlisted participant to registered.
     *
     * Capacity is re-checked under a session row lock so a promotion never
     * overbooks the session.
     */
    public function promoteFromWaitlist(OpenPlaySession $session): ?OpenPlayParticipant
    {
        return $this->transaction(function () use ($session): ?OpenPlayParticipant {
            $locked = OpenPlaySession::query()->lockForUpdate()->find($session->id);

            if ($locked === null || ! $this->hasCapacity($locked)) {
                return null;
            }

            $next = $locked->participants()
                ->where('status', 'waitlisted')
                ->orderBy('waitlist_position')
                ->orderBy('created_at')
                ->first();

            if ($next === null) {
                return null;
            }

            $next->transitionTo(ParticipantState::Registered);
            $next->status = 'registered';
            $next->waitlist_position = null;
            $next->save();

            $this->renumberWaitlist($locked);

            return $next;
        });
    }

    /**
     * Check in all registered players and move everyone present to the waiting
     * queue. Called when a session starts so the first matches are planned
     * without manual check-in or matchmaking steps.
     */
    public function activateCheckedInParticipants(OpenPlaySession $session): int
    {
        $present = $session->participants()
            ->whereIn('status', ['registered', 'checked_in'])
            ->get();

        $activated = 0;

        foreach ($present as $participant) {
            $state = $participant->participant_state;

            if ($state === ParticipantState::Registered) {
                $participant->transitionTo(ParticipantState::CheckedIn);
                $participant->checked_in_at ??= Carbon::now();
                $participant->save();
                $state = $participant->participant_state;
            }

            if ($state !== ParticipantState::CheckedIn && $state !== ParticipantState::Waiting) {
                continue;
            }

            $this->queueManager->enqueue($participant);
            $activated++;
        }

        return $activated;
    }

    /**
     * Get the participant record for a user in a session.
     */
    public function findParticipant(OpenPlaySession $session, int $userId): ?OpenPlayParticipant
    {
        return $session->participants()
            ->where('user_id', $userId)
            ->whereNotIn('status', ['cancelled'])
            ->first();
    }

    /**
     * Check if a user is registered for a session.
     */
    public function isRegistered(OpenPlaySession $session, int $userId): bool
    {
        return $this->findParticipant($session, $userId) !== null;
    }

    private function nextWaitlistPosition(OpenPlaySession $session): int
    {
        return (int) $session->participants()
            ->where('status', 'waitlisted')
            ->max('waitlist_position') + 1;
    }

    private function renumberWaitlist(OpenPlaySession $session): void
    {
        $waitlisted = $session->participants()
            ->where('status', 'waitlisted')
            ->orderBy('waitlist_position')
            ->orderBy('created_at')
            ->get();

        foreach ($waitlisted as $index => $participant) {
            $participant->waitlist_position = $index + 1;
            $participant->save();
        }
    }

    /**
     * Whether the session still has an open seat for a registered player.
     *
     * Mirrors the legacy active-count convention: only registered, checked-in
     * and completed participants occupy seats; waitlisted players do not.
     */
    private function hasCapacity(OpenPlaySession $session): bool
    {
        if ($session->max_participants === null) {
            return true;
        }

        $activeCount = $session->participants()
            ->whereIn('status', ['registered', 'checked_in', 'completed'])
            ->count();

        return $activeCount < (int) $session->max_participants;
    }
}
