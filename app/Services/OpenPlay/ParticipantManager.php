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

    private function registrations(): Registrations
    {
        return app(Registrations::class);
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
        ?int $preferredGroupId = null,
    ): OpenPlayParticipant {
        if (! $session->status->acceptsRegistrations()) {
            throw new RuntimeException("Registration isn't open for this session.");
        }

        // Check if already registered
        $existing = $session->participants()
            ->where('user_id', $user->id)
            ->whereNotIn('status', OpenPlayParticipant::OUT)
            ->first();

        if ($existing !== null) {
            throw new RuntimeException('This player is already registered for this session.');
        }

        return $this->registrations()->join($session, $user, [
            'is_member' => $isMember,
            'fee' => $feeDue,
            'group_id' => $preferredGroupId,
        ]);
    }

    /**
     * Check in a registered participant, adding them to the queue.
     */
    public function checkIn(OpenPlayParticipant $participant, int $actorId): void
    {
        $session = $participant->session;

        if (! $session->status->acceptsCheckIn()) {
            throw new RuntimeException("Check-in isn't open for this session yet.");
        }

        $currentState = $participant->participant_state ?? ParticipantState::Registered;

        if ($currentState !== ParticipantState::Registered) {
            throw new RuntimeException("This player can't be checked in right now (status: {$currentState->label()}).");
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
            throw new RuntimeException("This check-in can't be undone right now (status: {$currentState->label()}).");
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

        $this->registrations()->afterLeaving($participant->session, $participant, User::query()->find($actorId));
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
     * Give the open spots to the waitlist, the way the host set it up.
     *
     * @return OpenPlayParticipant|null The first player who was moved up.
     */
    public function promoteFromWaitlist(OpenPlaySession $session): ?OpenPlayParticipant
    {
        return $this->registrations()->moveUp($session)->first();
    }

    /**
     * Move everyone who checked in to the waiting queue. Called when a session
     * starts, so the first matches are planned from the players who are there.
     * Registered players who haven't arrived join the line when they check in.
     */
    public function activateCheckedInParticipants(OpenPlaySession $session): int
    {
        $present = $session->participants()
            ->whereIn('status', ['registered', 'checked_in'])
            ->get()
            // Read through the model: older rows keep their state in other columns.
            ->filter(fn (OpenPlayParticipant $p): bool => in_array(
                $p->participant_state,
                [ParticipantState::CheckedIn, ParticipantState::Waiting],
                true,
            ));

        $activated = 0;

        foreach ($present as $participant) {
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
            ->whereNotIn('status', OpenPlayParticipant::NOT_IN)
            ->first();
    }

    /**
     * Check if a user is registered for a session.
     */
    public function isRegistered(OpenPlaySession $session, int $userId): bool
    {
        return $this->findParticipant($session, $userId) !== null;
    }
}
