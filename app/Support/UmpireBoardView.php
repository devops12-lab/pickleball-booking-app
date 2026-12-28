<?php

namespace App\Support;

use App\Enums\MatchLifecycleStatus;
use App\Models\MatchResultSubmission;
use App\Models\OpenPlayCourtAllocation;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlaySession;
use App\Models\Tournament;
use App\Models\TournamentMatch;
use App\Models\UmpireAssignment;
use App\Support\Compat\CompetitionView;
use Illuminate\Support\Collection;

/**
 * What an umpire sees: their courts with the current, upcoming and finished
 * matches, and what a host sees: every umpire an event has had.
 */
class UmpireBoardView
{
    private const PAST_LIMIT = 10;

    private const MATCH_LIMIT = 10;

    /**
     * @return array{active: list<array<string, mixed>>, past: list<array<string, mixed>>}
     */
    public function forUmpire(int $userId): array
    {
        $assignments = UmpireAssignment::query()->with('court.tenant.venueProfile')->where('user_id', $userId);

        return [
            'active' => (clone $assignments)->active()->orderBy('started_at')->get()
                ->map(fn (UmpireAssignment $assignment): ?array => $this->assignment($assignment))
                ->filter()->values()->all(),
            'past' => (clone $assignments)->where('status', UmpireAssignment::STATUS_ENDED)
                ->orderByDesc('ended_at')->orderByDesc('id')->limit(self::PAST_LIMIT)->get()
                ->map(fn (UmpireAssignment $assignment): ?array => $this->assignment($assignment))
                ->filter()->values()->all(),
        ];
    }

    /**
     * Every umpire this event has had, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function history(OpenPlaySession|Tournament $event): array
    {
        return UmpireAssignment::query()
            ->with(['court:id,name', 'umpire:id,name', 'assigner:id,name'])
            ->forEvent($event)
            ->orderByDesc('started_at')
            ->orderByDesc('id')
            ->get()
            ->map(fn (UmpireAssignment $assignment): array => [
                'id' => (string) $assignment->id,
                'court_id' => (string) $assignment->court_id,
                'court_name' => (string) ($assignment->court?->name ?? 'Court'),
                'umpire' => ['id' => (string) $assignment->user_id, 'name' => (string) ($assignment->umpire?->name ?? 'Umpire')],
                'assigned_by' => $assignment->assigner?->name,
                'status' => $assignment->status,
                'end_reason' => $assignment->end_reason,
                'started_at' => $assignment->started_at?->toIso8601String(),
                'ended_at' => $assignment->ended_at?->toIso8601String(),
            ])
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>|null Null when the event was deleted.
     */
    private function assignment(UmpireAssignment $assignment): ?array
    {
        $event = $assignment->event();

        if ($event === null) {
            return null;
        }

        $isTournament = $event instanceof Tournament;
        $matches = $isTournament
            ? $this->tournamentMatches($assignment, $event)
            : $this->sessionMatches($assignment, $event);

        return [
            'id' => (string) $assignment->id,
            'event_type' => $assignment->event_type,
            'event_id' => (string) $event->id,
            'event_name' => (string) ($isTournament ? $event->name : $event->title),
            'event_status' => $isTournament ? CompetitionView::status($event->status) : $event->status->value,
            'event_link' => $isTournament ? "/tournaments/{$event->slug}" : "/sessions/{$event->id}",
            'starts_at' => $event->starts_at?->toIso8601String(),
            'ends_at' => $event->ends_at?->toIso8601String(),
            'timezone' => $assignment->court?->tenant?->venueProfile?->timezone ?: 'Asia/Manila',
            'venue_name' => EventPlace::name($event),
            'court_id' => (string) $assignment->court_id,
            'court_name' => (string) ($assignment->court?->name ?? 'Court'),
            'status' => $assignment->status,
            'end_reason' => $assignment->end_reason,
            'assigned_at' => $assignment->started_at?->toIso8601String(),
            'ended_at' => $assignment->ended_at?->toIso8601String(),
        ] + $matches;
    }

    /**
     * @return array{current: ?array<string, mixed>, upcoming: list<array<string, mixed>>, completed: list<array<string, mixed>>}
     */
    private function sessionMatches(UmpireAssignment $assignment, OpenPlaySession $session): array
    {
        $onCourt = OpenPlayMatch::query()
            ->where('open_play_session_id', $session->id)
            ->where('court_id', $assignment->court_id)
            ->withExists(['submissions as has_pending_review' => fn ($query) => $query
                ->where('status', MatchResultSubmission::STATUS_PENDING)]);

        $open = collect();

        if ($assignment->status === UmpireAssignment::STATUS_ACTIVE) {
            $open = (clone $onCourt)
                ->where(fn ($query) => $query
                    ->whereNull('scorer_user_id')
                    ->orWhere('scorer_user_id', $assignment->user_id))
                ->orderBy('match_number')
                ->orderBy('id')
                ->get()
                ->reject(fn (OpenPlayMatch $match): bool => $match->status->isTerminal())
                ->values();
        }

        // The court holds one match at a time; the others are waiting for it.
        $heldMatchId = OpenPlayCourtAllocation::query()
            ->where('open_play_session_id', $session->id)
            ->where('court_id', $assignment->court_id)
            ->value('current_match_id');
        $current = $open->firstWhere('id', $heldMatchId);

        $done = $this->during($assignment, (clone $onCourt)
            ->where('scorer_user_id', $assignment->user_id)
            ->orderByDesc('ended_at')
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->filter(fn (OpenPlayMatch $match): bool => $match->status === MatchLifecycleStatus::Completed && ! $match->is_bye));

        return [
            'current' => $current === null ? null : $this->sessionMatch($current, $session, true),
            'upcoming' => $open->reject(fn (OpenPlayMatch $match): bool => $match->is($current))
                ->take(self::MATCH_LIMIT)
                ->map(fn (OpenPlayMatch $match): array => $this->sessionMatch($match, $session))
                ->values()->all(),
            'completed' => $done->map(fn (OpenPlayMatch $match): array => $this->sessionMatch($match, $session))->values()->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function sessionMatch(OpenPlayMatch $match, OpenPlaySession $session, bool $isOnCourt = false): array
    {
        $state = match (true) {
            (bool) $match->has_pending_review => 'under_review',
            $match->status === MatchLifecycleStatus::Completed => 'final',
            $match->status === MatchLifecycleStatus::AwaitingConfirmation => 'submitted',
            $match->status->isPreStart() => $isOnCourt ? 'ready' : 'waiting',
            default => 'live',
        };

        return [
            'id' => (string) $match->id,
            'label' => UmpireMatchLabel::number($match),
            'stage' => UmpireMatchLabel::stage($match),
            'teams' => UmpireMatchLabel::teams($match),
            'score' => $match->score,
            'state' => $state,
            'scoring_url' => $match->match_id === null ? null : "/matches/{$match->match_id}?session={$session->id}",
        ];
    }

    /**
     * @return array{current: ?array<string, mixed>, upcoming: list<array<string, mixed>>, completed: list<array<string, mixed>>}
     */
    private function tournamentMatches(UmpireAssignment $assignment, Tournament $tournament): array
    {
        $slots = TournamentMatch::query()
            ->with(['game', 'participant1.user', 'participant1.partner', 'participant2.user', 'participant2.partner'])
            ->where('tournament_id', $tournament->id)
            ->where('court_id', $assignment->court_id)
            ->whereHas('game', fn ($query) => $query->where('scorer_id', $assignment->user_id))
            ->orderBy('round_number')
            ->orderBy('match_number')
            ->orderBy('id')
            ->get();

        $isActive = $assignment->status === UmpireAssignment::STATUS_ACTIVE;
        $open = $isActive
            ? $slots->filter(fn (TournamentMatch $slot): bool => ! in_array($slot->game?->status, ['completed', 'voided'], true))->values()
            : collect();
        $current = $open->first(fn (TournamentMatch $slot): bool => $slot->game?->status === 'in_progress')
            ?? $open->first();

        return [
            'current' => $current === null ? null : $this->tournamentMatch($current, true),
            'upcoming' => $open->reject(fn (TournamentMatch $slot): bool => $slot->is($current))
                ->take(self::MATCH_LIMIT)
                ->map(fn (TournamentMatch $slot): array => $this->tournamentMatch($slot, false))
                ->values()->all(),
            'completed' => $this->during(
                $assignment,
                $slots->filter(fn (TournamentMatch $slot): bool => $slot->game?->status === 'completed')->reverse(),
            )->map(fn (TournamentMatch $slot): array => $this->tournamentMatch($slot, false))->values()->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function tournamentMatch(TournamentMatch $slot, bool $isNext): array
    {
        return [
            'id' => (string) $slot->id,
            'label' => UmpireMatchLabel::number($slot),
            'stage' => UmpireMatchLabel::stage($slot),
            'teams' => UmpireMatchLabel::teams($slot),
            'score' => $slot->score ?: $slot->game?->score,
            'state' => match ($slot->game?->status) {
                'completed' => 'final',
                'awaiting_confirmation' => 'submitted',
                'disputed' => 'under_review',
                'in_progress' => 'live',
                default => $isNext ? 'ready' : 'waiting',
            },
            'scoring_url' => $slot->match_id === null ? null : "/matches/{$slot->match_id}",
        ];
    }

    /**
     * Matches that finished while this assignment lasted. The same umpire can
     * have the court twice in one event.
     *
     * @template TMatch of OpenPlayMatch|TournamentMatch
     *
     * @param  Collection<int, TMatch>  $matches
     * @return Collection<int, TMatch>
     */
    private function during(UmpireAssignment $assignment, Collection $matches): Collection
    {
        return $matches
            ->filter(function (OpenPlayMatch|TournamentMatch $match) use ($assignment): bool {
                $endedAt = $match instanceof TournamentMatch ? $match->game?->ended_at : $match->ended_at;

                return $endedAt === null
                    || (($assignment->started_at === null || $endedAt->gte($assignment->started_at))
                        && ($assignment->ended_at === null || $endedAt->lte($assignment->ended_at)));
            })
            ->take(self::MATCH_LIMIT);
    }
}
