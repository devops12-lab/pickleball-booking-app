<?php

namespace App\Services;

use App\Enums\MatchLifecycleStatus;
use App\Models\Court;
use App\Models\GameMatch;
use App\Models\OpenPlayCourtAllocation;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlaySession;
use App\Models\Tournament;
use App\Models\TournamentMatch;
use App\Models\UmpireAssignment;
use App\Models\User;
use App\Support\Compat\CompetitionView;
use App\Support\OpenPlay\ResultConflictException;
use App\Support\OpenPlay\RetriesTransactions;
use App\Support\UmpireOverlapException;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Keeps an umpire on a court for a whole session or tournament. Only ending
 * the event, or a host removing or replacing the umpire, ends an assignment.
 */
class UmpireAssignmentManager
{
    use RetriesTransactions;

    /** Length used for a tournament without an end time. */
    private const DEFAULT_TOURNAMENT_HOURS = 8;

    public function __construct(private readonly UmpireNotifier $notifier) {}

    /**
     * Put an umpire on a court, or take the current one off it. Assigning the
     * same umpire again changes nothing.
     *
     * @throws ResultConflictException When the event has ended.
     * @throws UmpireOverlapException When the umpire is busy and the host didn't confirm.
     */
    public function assign(
        OpenPlaySession|Tournament $event,
        Court $court,
        ?User $umpire,
        int $actorId,
        bool $allowOverlap = false,
    ): ?UmpireAssignment {
        return $this->transaction(function () use ($event, $court, $umpire, $actorId, $allowOverlap): ?UmpireAssignment {
            $event->newQuery()->lockForUpdate()->findOrFail($event->getKey());
            $current = $this->current($event, (int) $court->id);

            if ($current !== null && $umpire !== null && (int) $current->user_id === (int) $umpire->id) {
                return $current;
            }

            if ($umpire !== null) {
                if ($this->endReasonFor($event) !== null) {
                    throw new ResultConflictException('This event has ended, so its umpires can no longer change.');
                }

                if (! $allowOverlap) {
                    $this->ensureIsFree($umpire, $event, (int) $court->id);
                }
            }

            if ($current !== null) {
                $this->end(
                    $current,
                    $event,
                    $umpire === null ? UmpireAssignment::ENDED_REMOVED : UmpireAssignment::ENDED_REPLACED,
                    $actorId,
                );
            }

            $assignment = null;

            if ($umpire !== null) {
                $type = UmpireAssignment::eventTypeOf($event);
                $assignment = UmpireAssignment::query()->create([
                    'event_type' => $type,
                    'event_id' => $event->id,
                    'court_id' => $court->id,
                    'user_id' => $umpire->id,
                    'assigned_by' => $actorId,
                    'status' => UmpireAssignment::STATUS_ACTIVE,
                    'started_at' => now(),
                    'active_key' => "{$type}:{$event->id}:{$court->id}",
                ]);
                $this->notifier->assigned($assignment, $event);
            }

            if ($event instanceof Tournament) {
                $this->handOverTournamentMatches($event, (int) $court->id, $current, $assignment);
                $this->announceTournamentMatches($event);
            }

            return $assignment;
        });
    }

    public function current(OpenPlaySession|Tournament $event, int $courtId): ?UmpireAssignment
    {
        return UmpireAssignment::query()
            ->forEvent($event)
            ->active()
            ->where('court_id', $courtId)
            ->first();
    }

    /**
     * An open play match took a court: it gets that court's umpire, who is told
     * it's ready. The umpire of the court it left is told too.
     */
    public function matchPlaced(OpenPlayCourtAllocation $allocation, OpenPlayMatch $match, ?int $previousCourtId): void
    {
        $match->loadMissing(['session', 'gameMatch']);
        $courtId = (int) $allocation->court_id;
        $hasMoved = $previousCourtId !== null && $previousCourtId !== $courtId;
        $placement = (string) ($allocation->assigned_at?->timestamp ?? now()->timestamp);

        if ($hasMoved) {
            $this->leaveCourt($match, $previousCourtId, $courtId, $placement);
        }

        $hasOwnScorer = $match->scorer_user_id !== null || filled($match->scorer_tag);

        if (! $hasOwnScorer && ($allocation->scorer_user_id !== null || filled($allocation->scorer_tag))) {
            $match->scoring_mode = $allocation->scoring_mode ?: 'live_scorer';
            $match->scorer_user_id = $allocation->scorer_user_id;
            $match->scorer_tag = $allocation->scorer_tag;
            $match->save();
        }

        $game = $match->match_id === null ? null : GameMatch::query()->find($match->match_id);

        if ($game !== null && $hasMoved) {
            $game->court_id = $courtId;
            $game->scorer_id = $match->scorer_user_id ?? $match->session?->host_id ?? $game->scorer_id;
            $game->save();
        }

        $court = $allocation->court;

        if ($match->scorer_user_id !== null && $court !== null) {
            $this->notifier->matchReady((int) $match->scorer_user_id, $match, $court, $placement);
        }
    }

    /**
     * An open play match waits for a court that is still busy.
     */
    public function matchQueued(OpenPlayMatch $match): void
    {
        $session = $match->loadMissing('session')->session;
        $assignment = $session === null || $match->court_id === null
            ? null
            : $this->current($session, (int) $match->court_id);

        if ($assignment?->court !== null) {
            $this->notifier->matchUpcoming((int) $assignment->user_id, $match, $assignment->court);
        }
    }

    /**
     * Who scores a new tournament match: the court's umpire, else the organizer.
     */
    public function tournamentScorerId(Tournament $tournament, ?int $courtId): ?int
    {
        $umpireId = $courtId === null ? null : $this->current($tournament, $courtId)?->user_id;

        return $umpireId ?? $tournament->organizer_id;
    }

    /**
     * Tell each umpire which tournament match is next on their court. A draw
     * fills every court at once, so only the first waiting match is announced
     * and the next one follows when it's done.
     */
    public function announceTournamentMatches(Tournament $tournament): void
    {
        if (CompetitionView::status($tournament->status) !== 'in_progress') {
            return;
        }

        $assignments = UmpireAssignment::query()->with('court')->forEvent($tournament)->active()->get();

        foreach ($assignments as $assignment) {
            $slots = TournamentMatch::query()
                ->with('game')
                ->where('tournament_id', $tournament->id)
                ->where('court_id', $assignment->court_id)
                ->whereNull('winner_id')
                ->whereHas('game', fn ($query) => $query->whereIn('status', ['scheduled', 'in_progress']))
                ->orderBy('round_number')
                ->orderBy('match_number')
                ->orderBy('id')
                ->get();

            if ($slots->contains(fn (TournamentMatch $slot): bool => $slot->game?->status === 'in_progress')) {
                continue;
            }

            $next = $slots->first();

            if ($next?->game === null || $assignment->court === null || (int) $next->game->scorer_id !== (int) $assignment->user_id) {
                continue;
            }

            $this->notifier->tournamentMatchReady((int) $assignment->user_id, $next, $next->game, $assignment->court, $tournament);
        }
    }

    /**
     * End every assignment of an event that was completed, cancelled or deleted.
     */
    public function endForEvent(OpenPlaySession|Tournament $event, string $reason): void
    {
        UmpireAssignment::query()
            ->with(['court', 'assigner'])
            ->forEvent($event)
            ->active()
            ->get()
            ->each(fn (UmpireAssignment $assignment) => $this->end($assignment, $event, $reason, null));
    }

    /**
     * End the assignments on courts that are no longer part of a session.
     *
     * @param  list<int>  $courtIds  The courts the session still uses.
     */
    public function endForRemovedCourts(OpenPlaySession $session, array $courtIds, int $actorId): void
    {
        $removed = UmpireAssignment::query()
            ->with('court')
            ->forEvent($session)
            ->active()
            ->whereNotIn('court_id', $courtIds)
            ->get();

        foreach ($removed as $assignment) {
            $this->end($assignment, $session, UmpireAssignment::ENDED_REMOVED, $actorId);
        }

        OpenPlayCourtAllocation::query()
            ->where('open_play_session_id', $session->id)
            ->whereIn('court_id', $removed->pluck('court_id'))
            ->update(['scorer_user_id' => null]);
    }

    public function announceNewTime(OpenPlaySession|Tournament $event): void
    {
        UmpireAssignment::query()
            ->with('court')
            ->forEvent($event)
            ->active()
            ->get()
            ->each(fn (UmpireAssignment $assignment) => $this->notifier->rescheduled($assignment, $event));
    }

    /**
     * Why the event's assignments are over, or null while it can still be played.
     */
    public function endReasonFor(OpenPlaySession|Tournament $event): ?string
    {
        $status = $event instanceof Tournament
            ? CompetitionView::status($event->status)
            : $event->status->value;

        return match ($status) {
            'completed' => UmpireAssignment::ENDED_COMPLETED,
            'cancelled' => UmpireAssignment::ENDED_CANCELLED,
            default => null,
        };
    }

    private function end(UmpireAssignment $assignment, OpenPlaySession|Tournament $event, string $reason, ?int $actorId): void
    {
        $assignment->update([
            'status' => UmpireAssignment::STATUS_ENDED,
            'end_reason' => $reason,
            'ended_by' => $actorId,
            'ended_at' => now(),
            'active_key' => null,
        ]);
        $this->notifier->ended($assignment, $event);
    }

    /**
     * A match that moves drops the umpire it inherited, not one picked for it.
     */
    private function leaveCourt(OpenPlayMatch $match, int $fromCourtId, int $toCourtId, string $placement): void
    {
        $session = $match->session;
        $assignment = $session === null ? null : $this->current($session, $fromCourtId);

        if ($assignment === null) {
            return;
        }

        $to = Court::query()->find($toCourtId);

        if ($assignment->court !== null && $to !== null) {
            $this->notifier->matchMoved((int) $assignment->user_id, $match, $assignment->court, $to, $placement);
        }

        if ((int) $match->scorer_user_id === (int) $assignment->user_id) {
            $match->scorer_user_id = null;
            $match->save();
        }
    }

    /**
     * Unfinished matches on the court go to the new umpire, or back to the
     * organizer. A match given to someone else by hand stays theirs, and
     * finished matches keep the umpire who scored them.
     */
    private function handOverTournamentMatches(
        Tournament $tournament,
        int $courtId,
        ?UmpireAssignment $previous,
        ?UmpireAssignment $assignment,
    ): void {
        GameMatch::query()
            ->where('tournament_id', $tournament->id)
            ->where('court_id', $courtId)
            ->whereIn('status', ['scheduled', 'in_progress'])
            ->whereIn('scorer_id', array_filter([$tournament->organizer_id, $previous?->user_id]))
            ->get()
            ->each(fn (GameMatch $game) => $game->update([
                'scorer_id' => $assignment->user_id ?? $tournament->organizer_id,
            ]));
    }

    /**
     * @throws UmpireOverlapException
     */
    private function ensureIsFree(User $umpire, OpenPlaySession|Tournament $event, int $courtId): void
    {
        [$starts, $ends] = $this->window($event);

        $others = UmpireAssignment::query()
            ->with('court')
            ->active()
            ->where('user_id', $umpire->id)
            ->get();

        foreach ($others as $other) {
            $isSameEvent = $other->event_type === UmpireAssignment::eventTypeOf($event)
                && $other->event_id === (int) $event->id;

            if ($isSameEvent && (int) $other->court_id === $courtId) {
                continue;
            }

            $otherEvent = $isSameEvent ? $event : $other->event();

            if ($otherEvent === null || $this->endReasonFor($otherEvent) !== null) {
                continue;
            }

            [$otherStarts, $otherEnds] = $this->window($otherEvent);

            if ($starts->lt($otherEnds) && $otherStarts->lt($ends)) {
                $court = $other->court?->name ?? 'another court';

                // Another host's event stays private: only its time matters here.
                throw new UmpireOverlapException($isSameEvent
                    ? "{$umpire->name} is already the umpire for {$court} in this event."
                    : "{$umpire->name} is already an umpire in another event at that time.");
            }
        }
    }

    /**
     * @return array{0: CarbonInterface, 1: CarbonInterface}
     */
    private function window(OpenPlaySession|Tournament $event): array
    {
        $starts = $event->starts_at ?? Carbon::now();
        $ends = $event->ends_at ?? $starts->copy()->addHours(self::DEFAULT_TOURNAMENT_HOURS);
        $isRunning = $event instanceof Tournament
            ? CompetitionView::status($event->status) === 'in_progress'
            : $event->status->isActive();

        // An event that runs late still needs its umpires.
        return [$starts, $isRunning && $ends->isPast() ? Carbon::now()->addMinute() : $ends];
    }

    /**
     * Whether an umpire change may still reach this match. Once its score is
     * sent, it keeps the umpire who scored it.
     */
    public static function canChangeUmpire(OpenPlayMatch $match): bool
    {
        return ! $match->status->isTerminal() && $match->status !== MatchLifecycleStatus::AwaitingConfirmation;
    }
}
