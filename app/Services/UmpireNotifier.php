<?php

namespace App\Services;

use App\Models\Court;
use App\Models\GameMatch;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlaySession;
use App\Models\Tournament;
use App\Models\TournamentMatch;
use App\Models\UmpireAssignment;
use App\Models\User;
use App\Support\Compat\NotificationService;
use App\Support\UmpireMatchLabel;

/**
 * Tells umpires about their courts and matches. Every notice has its own key,
 * so the same event is never announced twice.
 */
class UmpireNotifier
{
    private const CATEGORY = 'matches';

    public function assigned(UmpireAssignment $assignment, OpenPlaySession|Tournament $event): void
    {
        if ($assignment->assigned_by !== null && (int) $assignment->assigned_by === (int) $assignment->user_id) {
            return;
        }

        $host = $assignment->assigner?->name ?? 'The host';
        $court = $assignment->court?->name ?? 'a court';

        NotificationService::notifyOnce(
            "umpire:assigned:{$assignment->id}",
            (int) $assignment->user_id,
            self::CATEGORY,
            'scorer_assigned',
            "You're the umpire for {$court}",
            "{$host} assigned you to {$court} in {$this->eventName($event)}. You keep this court until the event ends or the host changes it.",
            $this->courtLink($event, (int) $assignment->court_id),
        );
    }

    public function ended(UmpireAssignment $assignment, OpenPlaySession|Tournament $event): void
    {
        if ($assignment->ended_by !== null && (int) $assignment->ended_by === (int) $assignment->user_id) {
            return;
        }

        $court = $assignment->court?->name ?? 'your court';
        $name = $this->eventName($event);

        if (in_array($assignment->end_reason, [UmpireAssignment::ENDED_COMPLETED, UmpireAssignment::ENDED_CANCELLED], true)) {
            $cancelled = $assignment->end_reason === UmpireAssignment::ENDED_CANCELLED;

            // One notice per event, however many courts the umpire had.
            NotificationService::notifyOnce(
                "umpire:event-ended:{$assignment->event_type}:{$assignment->event_id}",
                (int) $assignment->user_id,
                self::CATEGORY,
                'umpire_event_ended',
                $cancelled ? "{$name} was cancelled" : "{$name} has ended",
                $cancelled ? 'You have no more matches to score there.' : 'Your umpire duty is done. Thank you for scoring.',
                '/umpire',
            );

            return;
        }

        NotificationService::notifyOnce(
            "umpire:ended:{$assignment->id}",
            (int) $assignment->user_id,
            self::CATEGORY,
            'umpire_removed',
            "You're no longer the umpire for {$court}",
            $assignment->end_reason === UmpireAssignment::ENDED_REPLACED
                ? "Another umpire now has {$court} in {$name}. The matches you scored stay on record."
                : "The host ended your duty on {$court} in {$name}. The matches you scored stay on record.",
            '/umpire',
        );
    }

    public function rescheduled(UmpireAssignment $assignment, OpenPlaySession|Tournament $event): void
    {
        $starts = $event->starts_at;

        if ($starts === null) {
            return;
        }

        $local = $starts->copy()->setTimezone($assignment->court?->tenant?->venueProfile?->timezone ?: 'Asia/Manila');

        NotificationService::notifyOnce(
            "umpire:rescheduled:{$assignment->event_type}:{$assignment->event_id}:{$starts->timestamp}",
            (int) $assignment->user_id,
            self::CATEGORY,
            'umpire_rescheduled',
            "{$this->eventName($event)} has a new time",
            "It now starts {$local->format('l, F j')} at {$local->format('g:i A')}. You're still the umpire for {$assignment->court?->name}.",
            '/umpire',
        );
    }

    /**
     * The match has the court: the players are called and scoring is next.
     *
     * @param  string  $placement  Tells a match that returns to a court from a repeated request.
     */
    public function matchReady(int $umpireId, OpenPlayMatch $match, Court $court, string $placement): void
    {
        $this->announce(
            "umpire:match-ready:{$match->id}:{$court->id}:{$placement}",
            $umpireId,
            'umpire_match_ready',
            'Your next match is ready',
            $match,
            $court,
            $match->session,
            $match->match_id === null
                ? $this->courtLink($match->session, (int) $court->id)
                : "/matches/{$match->match_id}?session={$match->open_play_session_id}",
        );
    }

    /**
     * The match waits for this court while another one is still on it.
     */
    public function matchUpcoming(int $umpireId, OpenPlayMatch $match, Court $court): void
    {
        $this->announce(
            "umpire:match-upcoming:{$match->id}:{$court->id}",
            $umpireId,
            'umpire_match_upcoming',
            "Next up on {$court->name}",
            $match,
            $court,
            $match->session,
            '/umpire',
            'It starts when the current match ends.',
        );
    }

    public function tournamentMatchReady(int $umpireId, TournamentMatch $slot, GameMatch $game, Court $court, Tournament $tournament): void
    {
        $this->announce(
            "umpire:tournament-match-ready:{$game->id}:{$court->id}",
            $umpireId,
            'umpire_match_ready',
            'Your next match is ready',
            $slot,
            $court,
            $tournament,
            "/matches/{$game->id}",
        );
    }

    public function matchMoved(int $umpireId, OpenPlayMatch $match, Court $from, Court $to, string $placement): void
    {
        $number = UmpireMatchLabel::number($match);

        NotificationService::notifyOnce(
            "umpire:match-moved:{$match->id}:{$from->id}:{$placement}",
            $umpireId,
            self::CATEGORY,
            'umpire_match_moved',
            "{$number} moved to {$to->name}",
            "It's no longer on {$from->name} in {$this->eventName($match->session)}. You still have {$from->name}.",
            '/umpire',
        );
    }

    public function matchCancelled(int $umpireId, OpenPlayMatch $match): void
    {
        $court = $match->court?->name;

        NotificationService::notifyOnce(
            "umpire:match-cancelled:{$match->id}",
            $umpireId,
            self::CATEGORY,
            'umpire_match_cancelled',
            UmpireMatchLabel::number($match).' was cancelled',
            'You don\'t need to score it.'.($court === null ? '' : " You still have {$court} in {$this->eventName($match->session)}."),
            '/umpire',
        );
    }

    /**
     * Someone else says the score this umpire recorded is wrong.
     */
    public function scoreQuestioned(int $umpireId, OpenPlayMatch $match, int $submissionId): void
    {
        NotificationService::notifyOnce(
            "umpire:score-questioned:{$submissionId}",
            $umpireId,
            self::CATEGORY,
            'umpire_score_questioned',
            'A score you recorded was reported',
            UmpireMatchLabel::number($match)." in {$this->eventName($match->session)} was recorded as "
                .($match->score ?? 'a win').'. The host will check it and may ask you about it.',
            $match->match_id === null ? '/umpire' : "/matches/{$match->match_id}?session={$match->open_play_session_id}",
        );
    }

    /**
     * Where an umpire waits for, or opens, the match on their court.
     */
    public function courtLink(OpenPlaySession|Tournament $event, int $courtId): string
    {
        return $event instanceof Tournament ? '/umpire' : "/open-play/{$event->id}/courts/{$courtId}/score";
    }

    private function announce(
        string $key,
        int $umpireId,
        string $type,
        string $title,
        OpenPlayMatch|TournamentMatch $match,
        Court $court,
        OpenPlaySession|Tournament $event,
        string $link,
        string $next = 'Tap to open the scoreboard.',
    ): void {
        if (User::query()->whereKey($umpireId)->doesntExist()) {
            return;
        }

        [$teamA, $teamB] = UmpireMatchLabel::teams($match);
        $details = implode(', ', array_filter([
            $event instanceof Tournament ? 'tournament' : 'open play',
            UmpireMatchLabel::stage($match),
        ]));

        NotificationService::notifyOnce(
            $key,
            $umpireId,
            self::CATEGORY,
            $type,
            $title,
            UmpireMatchLabel::number($match)." on {$court->name}: {$teamA} vs {$teamB}. {$this->eventName($event)} ({$details}). {$next}",
            $link,
        );
    }

    private function eventName(OpenPlaySession|Tournament|null $event): string
    {
        return (string) (($event instanceof Tournament ? $event->name : $event?->title) ?: 'the event');
    }
}
