<?php

namespace App\Support\Events;

use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Models\Tournament;
use App\Models\TournamentParticipant;
use App\Models\UmpireAssignment;
use App\Support\Compat\CompetitionView;
use App\Support\Compat\Contract;
use App\Support\EventPlace;
use App\Support\EventVisibility;

/** The few things a session and a tournament answer the same way. */
final class EventRef
{
    public static function find(string $type, string $id): OpenPlaySession|Tournament|null
    {
        return $type === 'tournament'
            ? (new Tournament)->resolveRouteBinding($id)
            : (ctype_digit($id) ? OpenPlaySession::query()->find((int) $id) : null);
    }

    public static function name(OpenPlaySession|Tournament $event): string
    {
        return (string) ($event instanceof Tournament ? $event->name : $event->title);
    }

    /** The event's page in the player app. */
    public static function link(OpenPlaySession|Tournament $event): string
    {
        return $event instanceof Tournament
            ? '/tournaments/'.($event->slug ?: $event->id)
            : "/sessions/{$event->id}";
    }

    /** Where notices about the event are filed. */
    public static function category(OpenPlaySession|Tournament $event): string
    {
        return $event instanceof Tournament ? 'tournaments' : 'clubs';
    }

    public static function canManage(OpenPlaySession|Tournament $event, ?int $userId): bool
    {
        return $event instanceof Tournament
            ? CompetitionView::canManage($event, $userId)
            : Contract::canManageOpenPlay($event, $userId);
    }

    /** Whether someone may open the event's page. */
    public static function canView(OpenPlaySession|Tournament $event, ?int $userId, ?string $token = null): bool
    {
        return $event instanceof Tournament
            ? EventVisibility::canOpen($event, $userId, $token)
            : Contract::canViewOpenPlay($event, $userId, $token);
    }

    /** Playing in it, running it, or umpiring it. */
    public static function isIn(OpenPlaySession|Tournament $event, ?int $userId): bool
    {
        if ($userId === null) {
            return false;
        }

        return $event instanceof Tournament
            ? EventVisibility::isInTournament($event, $userId)
            : EventVisibility::isInSession($event, $userId) || UmpireAssignment::query()
                ->where('event_type', UmpireAssignment::EVENT_OPEN_PLAY)
                ->where('event_id', $event->id)
                ->where('user_id', $userId)
                ->exists();
    }

    /**
     * Everyone with a place, on the waitlist, or asking for one.
     *
     * @return list<int>
     */
    public static function playerIds(OpenPlaySession|Tournament $event): array
    {
        $ids = $event instanceof Tournament
            ? TournamentParticipant::query()
                ->where('tournament_id', $event->id)
                ->where(fn ($in) => $in->whereNull('status')->orWhere('status', '!=', 'withdrawn'))
                ->get(['user_id', 'partner_id'])
                ->flatMap(fn (TournamentParticipant $entry): array => [$entry->user_id, $entry->partner_id])
            : OpenPlayParticipant::query()
                ->where('open_play_session_id', $event->id)
                ->whereNotIn('status', OpenPlayParticipant::OUT)
                ->get(['user_id', 'invited_by'])
                // Whoever brought a guest hears about it for them.
                ->map(fn (OpenPlayParticipant $row): ?int => $row->contactId());

        return $ids->filter()->map(fn ($id): int => (int) $id)->unique()->values()->all();
    }

    public static function timezone(OpenPlaySession|Tournament $event): string
    {
        $venue = $event instanceof Tournament ? ($event->venue ?? $event->tenant) : $event->tenant;

        return (string) ($venue?->venueProfile?->timezone ?: EventFilters::TIMEZONE);
    }

    /** "Sat, Jan 3 at 6:00 PM, Smash Courts" */
    public static function whenAndWhere(OpenPlaySession|Tournament $event): string
    {
        $starts = $event->starts_at?->copy()->setTimezone(self::timezone($event));

        return ($starts === null ? '' : $starts->format('D, M j').' at '.$starts->format('g:i A').', ').EventPlace::name($event);
    }

    /**
     * What a notice is about, so an app can open the right place.
     *
     * @return array{event_type: string, event_id: string}
     */
    public static function about(OpenPlaySession|Tournament $event): array
    {
        return ['event_type' => EventVisibility::typeOf($event), 'event_id' => (string) $event->id];
    }
}
