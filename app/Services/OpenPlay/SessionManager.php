<?php

namespace App\Services\OpenPlay;

use App\Enums\SessionStatus;
use App\Events\OpenPlay\SessionStateChanged;
use App\Models\OpenPlaySession;
use App\Support\OpenPlay\RetriesTransactions;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Manages session lifecycle transitions and high-level session operations.
 *
 * Extracted from the monolithic OpenPlayController to provide a focused,
 * testable service for session state management.
 */
class SessionManager
{
    use RetriesTransactions;

    public function __construct(
        private readonly CourtAllocator $courtAllocator,
        private readonly QueueManager $queueManager,
    ) {}

    /**
     * Start a session: transitions to InProgress and initializes court allocations.
     */
    public function start(OpenPlaySession $session, int $actorId): void
    {
        $this->transaction(function () use ($session, $actorId): void {
            $locked = OpenPlaySession::query()->lockForUpdate()->findOrFail($session->id);

            if (! $locked->status->canTransitionTo(SessionStatus::InProgress)) {
                // Allow starting from Ready, CheckInOpen, or even Published (fast-start)
                $this->fastForwardToReady($locked, $actorId);
            }

            $locked->transitionTo(SessionStatus::InProgress, $actorId);

            // Initialize court allocations if not already done
            $this->courtAllocator->initializeCourts($locked);
        });

        $this->broadcastStateChange($session->fresh(), $actorId);
    }

    /**
     * Pause an in-progress session.
     */
    public function pause(OpenPlaySession $session, int $actorId): void
    {
        $session->transitionTo(SessionStatus::Paused, $actorId);
        $this->broadcastStateChange($session, $actorId);
    }

    /**
     * Resume a paused session.
     */
    public function resume(OpenPlaySession $session, int $actorId): void
    {
        $session->transitionTo(SessionStatus::InProgress, $actorId);
        $this->broadcastStateChange($session, $actorId);
    }

    /**
     * Begin completing the session (no new matches, finish active ones).
     */
    public function beginCompletion(OpenPlaySession $session, int $actorId): void
    {
        $session->transitionTo(SessionStatus::Completing, $actorId);
    }

    /**
     * Mark the session as fully completed.
     */
    public function complete(OpenPlaySession $session, int $actorId): void
    {
        $this->transaction(function () use ($session, $actorId): void {
            $locked = OpenPlaySession::query()->lockForUpdate()->findOrFail($session->id);

            // If currently InProgress/Paused, go through Completing first
            if ($locked->status === SessionStatus::InProgress || $locked->status === SessionStatus::Paused) {
                $locked->transitionTo(SessionStatus::Completing, $actorId);
            }

            $locked->transitionTo(SessionStatus::Completed, $actorId);
        });

        $this->broadcastStateChange($session->fresh(), $actorId);
    }

    /**
     * Cancel a session.
     */
    public function cancel(OpenPlaySession $session, int $actorId, ?string $reason = null): void
    {
        $session->transitionTo(SessionStatus::Cancelled, $actorId, $reason);
        $this->broadcastStateChange($session, $actorId);
    }

    /**
     * Publish a draft session, making it visible and open for registration.
     */
    public function publish(OpenPlaySession $session, int $actorId): void
    {
        DB::transaction(function () use ($session, $actorId): void {
            $locked = OpenPlaySession::query()->lockForUpdate()->findOrFail($session->id);

            if ($locked->status !== SessionStatus::Draft) {
                throw new RuntimeException('Only draft sessions can be published.');
            }

            $locked->transitionTo(SessionStatus::Published, $actorId);
            $locked->published_at = now();
            $locked->save();
        });

        $this->broadcastStateChange($session->fresh(), $actorId);
    }

    /**
     * Open registration for a published session.
     */
    public function openRegistration(OpenPlaySession $session, int $actorId): void
    {
        $session->transitionTo(SessionStatus::RegistrationOpen, $actorId);
        $this->broadcastStateChange($session, $actorId);
    }

    /**
     * Open check-in for a session with open registration.
     */
    public function openCheckIn(OpenPlaySession $session, int $actorId): void
    {
        $session->transitionTo(SessionStatus::CheckInOpen, $actorId);
        $this->broadcastStateChange($session, $actorId);
    }

    /**
     * Mark the session as ready to start.
     */
    public function markReady(OpenPlaySession $session, int $actorId): void
    {
        $session->transitionTo(SessionStatus::Ready, $actorId);
        $this->broadcastStateChange($session, $actorId);
    }

    /**
     * Fast-forward a session through intermediate states to Ready.
     * Useful when an organizer wants to start quickly without stepping through each state.
     */
    private function fastForwardToReady(OpenPlaySession $session, int $actorId): void
    {
        $path = match ($session->status) {
            SessionStatus::Draft => [
                SessionStatus::Published,
                SessionStatus::RegistrationOpen,
                SessionStatus::CheckInOpen,
                SessionStatus::Ready,
            ],
            SessionStatus::Published => [
                SessionStatus::RegistrationOpen,
                SessionStatus::CheckInOpen,
                SessionStatus::Ready,
            ],
            SessionStatus::RegistrationOpen => [
                SessionStatus::CheckInOpen,
                SessionStatus::Ready,
            ],
            SessionStatus::CheckInOpen => [
                SessionStatus::Ready,
            ],
            SessionStatus::Ready => [],
            default => throw new RuntimeException(
                "Cannot start session from {$session->status->label()} state."
            ),
        };

        foreach ($path as $state) {
            $session->transitionTo($state, $actorId);
        }
    }

    private function broadcastStateChange(OpenPlaySession $session, ?int $actorId): void
    {
        SessionStateChanged::dispatch(
            $session->id,
            $session->status->value,
            $session->status->label(),
            $actorId,
        );
    }
}
