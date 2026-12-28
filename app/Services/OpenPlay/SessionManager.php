<?php

namespace App\Services\OpenPlay;

use App\Enums\SessionStatus;
use App\Events\OpenPlay\SessionStateChanged;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlaySession;
use App\Support\OpenPlay\ResultConflictException;
use App\Support\OpenPlay\RetriesTransactions;
use Illuminate\Support\Collection;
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
        private readonly ?MatchLifecycleManager $matchLifecycleManager = null,
    ) {}

    private function matchLifecycleManager(): MatchLifecycleManager
    {
        return $this->matchLifecycleManager ?? app(MatchLifecycleManager::class);
    }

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
     * Mark the session as fully completed. Matches that never started are
     * cancelled and their courts are freed.
     *
     * @throws ResultConflictException When a match still needs a result.
     */
    public function complete(OpenPlaySession $session, int $actorId): void
    {
        $this->transaction(function () use ($session, $actorId): void {
            $locked = OpenPlaySession::query()->lockForUpdate()->findOrFail($session->id);
            $unfinished = $this->openMatches($locked);
            $playing = $unfinished->reject(fn (OpenPlayMatch $match): bool => $match->status->isPreStart())->count();

            if ($playing > 0) {
                throw new ResultConflictException($playing === 1
                    ? '1 match is still being played or waiting for its result. Record its result before you end the session.'
                    : "{$playing} matches are still being played or waiting for their results. Record the results before you end the session.");
            }

            $this->closeMatches($unfinished, 'The session ended', $actorId);

            // If currently InProgress/Paused, go through Completing first
            if ($locked->status === SessionStatus::InProgress || $locked->status === SessionStatus::Paused) {
                $locked->transitionTo(SessionStatus::Completing, $actorId);
            }

            $locked->transitionTo(SessionStatus::Completed, $actorId);
        });

        $this->broadcastStateChange($session->fresh(), $actorId);
    }

    /**
     * Cancel a session. Its unfinished matches are cancelled with it and
     * every court is freed.
     */
    public function cancel(OpenPlaySession $session, int $actorId, ?string $reason = null): void
    {
        $this->transaction(function () use ($session, $actorId, $reason): void {
            OpenPlaySession::query()->lockForUpdate()->findOrFail($session->id);

            $this->closeMatches($this->openMatches($session), $reason ?? 'The session was cancelled', $actorId);
            $session->transitionTo(SessionStatus::Cancelled, $actorId, $reason);
        });

        $this->broadcastStateChange($session, $actorId);
    }

    /**
     * @return Collection<int, OpenPlayMatch>
     */
    private function openMatches(OpenPlaySession $session): Collection
    {
        return $session->matches()
            ->get()
            // Closing each match needs its session; hand over the one already loaded.
            ->each(fn (OpenPlayMatch $match) => $match->setRelation('session', $session))
            ->reject(fn (OpenPlayMatch $match): bool => $match->status->isTerminal());
    }

    /**
     * @param  Collection<int, OpenPlayMatch>  $matches
     */
    private function closeMatches(Collection $matches, string $reason, int $actorId): void
    {
        foreach ($matches as $match) {
            $this->matchLifecycleManager()->voidMatch($match, $reason, $actorId, isSessionClosing: true);
        }
    }

    /**
     * Publish a draft session, making it visible and open for registration.
     */
    public function publish(OpenPlaySession $session, int $actorId): void
    {
        DB::transaction(function () use ($session, $actorId): void {
            $locked = OpenPlaySession::query()->lockForUpdate()->findOrFail($session->id);

            if ($locked->status !== SessionStatus::Draft) {
                throw new RuntimeException('This session is already published.');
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
                "This session can't be started right now (status: {$session->status->label()})."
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
