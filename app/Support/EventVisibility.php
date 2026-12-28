<?php

namespace App\Support;

use App\Models\Club;
use App\Models\EventInvite;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Models\Tournament;
use App\Models\UmpireAssignment;
use App\Models\User;
use App\Support\Compat\CompetitionView;
use App\Support\Compat\Contract;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Who may find and watch an event: everyone (public), people with its link
 * (unlisted), or only the people in it and those the host invited (private).
 *
 * A session has two of these. `of()` is its live board, `access()` is the
 * session itself. A members-only session is listed for everyone, so its club
 * can find it, while its board stays private.
 */
final class EventVisibility
{
    /** @var list<string> */
    public const OPTIONS = ['public', 'unlisted', 'private'];

    public static function of(Tournament|OpenPlaySession $event): string
    {
        $stored = (string) ($event->getAttributes()['visibility'] ?? '');

        if (in_array($stored, self::OPTIONS, true)) {
            return $stored;
        }

        return $event instanceof Tournament ? 'public' : 'private';
    }

    /** Who can find and open the event. */
    public static function access(Tournament|OpenPlaySession $event): string
    {
        if ($event instanceof Tournament) {
            return self::of($event);
        }

        $stored = (string) ($event->getAttributes()['access'] ?? '');

        return in_array($stored, self::OPTIONS, true) ? $stored : 'public';
    }

    /** `open_play` or `tournament`, as invites and messages store it. */
    public static function typeOf(Tournament|OpenPlaySession $event): string
    {
        return $event instanceof Tournament ? 'tournament' : 'open_play';
    }

    /** Whether someone can open the event's page and join it. */
    public static function canOpen(Tournament|OpenPlaySession $event, ?int $viewerId, ?string $token = null): bool
    {
        $access = self::access($event);

        return $access === 'public'
            || ($access === 'unlisted' && self::hasValidToken($event, $token))
            || self::isInvited($event, $viewerId)
            || ($event instanceof Tournament
                ? self::isInTournament($event, $viewerId)
                : self::isKnownToSession($event, $viewerId));
    }

    /** Invited by the host, or through a link that still works. */
    public static function isInvited(Tournament|OpenPlaySession $event, ?int $viewerId): bool
    {
        return $viewerId !== null && EventInvite::query()
            ->where('event_type', self::typeOf($event))
            ->where('event_id', $event->id)
            ->where('user_id', $viewerId)
            ->when(self::access($event) === 'private', fn ($query) => $query->where('source', EventInvite::SOURCE_INVITE))
            ->exists();
    }

    /**
     * Someone signed in who opened a link-only event with its link keeps access
     * to it, so the pages behind it and joining don't need the link again.
     */
    public static function rememberLink(Tournament|OpenPlaySession $event, ?int $viewerId, ?string $token): void
    {
        if ($viewerId === null || self::access($event) !== 'unlisted' || ! self::hasValidToken($event, $token)) {
            return;
        }

        EventInvite::query()->firstOrCreate(
            ['event_type' => self::typeOf($event), 'event_id' => $event->id, 'user_id' => $viewerId],
            ['source' => EventInvite::SOURCE_LINK],
        );
    }

    /**
     * Only the sessions this person can find in a list. Someone the host let in
     * by link or invite finds the session there too.
     *
     * @param  Builder<OpenPlaySession>  $query
     */
    public static function limitSessions(Builder $query, ?int $viewerId): void
    {
        $query->where(function (Builder $open) use ($viewerId): void {
            $open->where('open_play_sessions.access', 'public');

            if ($viewerId === null || self::isPlatformAdmin($viewerId)) {
                $open->when($viewerId !== null, fn (Builder $all): Builder => $all->orWhereNotNull('open_play_sessions.id'));

                return;
            }

            $open->orWhere(fn (Builder $run): Builder => self::sessionsRunBy($run, $viewerId))
                ->orWhereHas('participants', fn (Builder $people): Builder => $people
                    ->where('user_id', $viewerId)
                    ->whereNotIn('status', OpenPlayParticipant::OUT))
                ->orWhereExists(fn ($invites) => self::invitesTo($invites, 'open_play', 'open_play_sessions.id', 'open_play_sessions.access', $viewerId));
        });
    }

    /**
     * Sessions someone runs: as host, co-host, club organizer or venue staff.
     *
     * @param  Builder<OpenPlaySession>  $query
     * @return Builder<OpenPlaySession>
     */
    public static function sessionsRunBy(Builder $query, int $userId): Builder
    {
        return $query
            ->where('open_play_sessions.host_id', $userId)
            ->orWhereHas('cohosts', fn (Builder $people): Builder => $people->whereKey($userId))
            ->orWhere(fn (Builder $club): Builder => $club
                ->where('open_play_sessions.organizer_type', 'community')
                ->whereIn('open_play_sessions.organizer_id', self::clubsRunBy($userId, ['owner', 'admin', 'manager', 'organizer'])))
            ->orWhere(fn (Builder $venue): Builder => $venue
                ->where(fn (Builder $type): Builder => $type
                    ->whereNull('open_play_sessions.organizer_type')
                    ->orWhereNotIn('open_play_sessions.organizer_type', ['community', 'personal']))
                ->whereIn('open_play_sessions.tenant_id', self::venuesRunBy($userId)));
    }

    /**
     * Only the tournaments this person can find in a list.
     *
     * @param  Builder<Tournament>  $query
     */
    public static function limitTournaments(Builder $query, ?int $viewerId): void
    {
        $query->where(function (Builder $open) use ($viewerId): void {
            $open->whereNull('tournaments.visibility')->orWhereNotIn('tournaments.visibility', ['unlisted', 'private']);

            if ($viewerId === null || self::isPlatformAdmin($viewerId)) {
                $open->when($viewerId !== null, fn (Builder $all): Builder => $all->orWhereNotNull('tournaments.id'));

                return;
            }

            $open->orWhere(fn (Builder $run): Builder => self::tournamentsRunBy($run, $viewerId))
                ->orWhereIn('tournaments.venue_id', self::venuesRunBy($viewerId))
                ->orWhereIn('tournaments.tenant_id', self::venuesRunBy($viewerId))
                ->orWhereHas('participants', fn (Builder $people): Builder => $people
                    ->where(fn (Builder $mine): Builder => $mine->where('user_id', $viewerId)->orWhere('partner_id', $viewerId))
                    ->where(fn (Builder $in): Builder => $in->whereNull('status')->orWhere('status', '!=', 'withdrawn')))
                ->orWhereExists(fn ($duty) => $duty->select(DB::raw(1))->from('umpire_assignments')
                    ->where('event_type', UmpireAssignment::EVENT_TOURNAMENT)
                    ->whereColumn('event_id', 'tournaments.id')
                    ->where('user_id', $viewerId))
                ->orWhereExists(fn ($invites) => self::invitesTo($invites, 'tournament', 'tournaments.id', 'tournaments.visibility', $viewerId));
        });
    }

    /**
     * Tournaments someone runs, with the same rule as `CompetitionView::canManage`.
     *
     * @param  Builder<Tournament>  $query
     * @return Builder<Tournament>
     */
    public static function tournamentsRunBy(Builder $query, int $userId): Builder
    {
        $clubs = Club::query()
            ->where(fn (Builder $club): Builder => $club
                ->where('creator_id', $userId)
                ->orWhereIn('id', self::clubsRunBy($userId, ['owner', 'manager', 'organizer'])))
            ->select('id');

        return $query
            ->where('tournaments.organizer_id', $userId)
            ->orWhere(fn (Builder $club): Builder => $club
                ->where('tournaments.host_type', 'community')
                ->whereIn(DB::raw('coalesce(tournaments.host_id, tournaments.tenant_id)'), $clubs))
            ->orWhere(fn (Builder $venue): Builder => $venue
                ->where(fn (Builder $type): Builder => $type->whereNull('tournaments.host_type')->orWhereIn('tournaments.host_type', ['', 'venue']))
                ->whereIn(DB::raw('coalesce(tournaments.host_id, tournaments.tenant_id)'), self::venuesRunBy($userId)));
    }

    public static function hasValidToken(Tournament|OpenPlaySession $event, ?string $token): bool
    {
        $expected = (string) ($event->getAttributes()['share_token'] ?? '');

        return $expected !== '' && $token !== null && hash_equals($expected, $token);
    }

    public static function canWatchTournament(Tournament $tournament, ?int $viewerId, ?string $token = null): bool
    {
        return self::canOpen($tournament, $viewerId, $token);
    }

    /** The host, the venue's team, the players, the umpires and platform admins. */
    public static function isInTournament(Tournament $tournament, ?int $viewerId): bool
    {
        if ($viewerId === null) {
            return false;
        }

        return CompetitionView::canManage($tournament, $viewerId)
            || CompetitionView::canManageVenue((int) ($tournament->venue_id ?? $tournament->tenant_id), $viewerId)
            || CompetitionView::myEntry($tournament, $viewerId) !== null
            || UmpireAssignment::query()
                ->where('event_type', UmpireAssignment::EVENT_TOURNAMENT)
                ->where('event_id', $tournament->id)
                ->where('user_id', $viewerId)
                ->exists()
            || self::isPlatformAdmin($viewerId);
    }

    /** The host, the venue's team, the players and platform admins. */
    public static function isInSession(OpenPlaySession $session, ?int $viewerId): bool
    {
        if ($viewerId === null) {
            return false;
        }

        return Contract::canManageOpenPlay($session, $viewerId)
            || CompetitionView::canManageVenue((int) $session->tenant_id, $viewerId)
            || $session->participants()->where('user_id', $viewerId)->whereNotIn('status', OpenPlayParticipant::NOT_IN)->exists()
            || self::isPlatformAdmin($viewerId);
    }

    /**
     * Changes who can watch and, for a session, who can find and join it.
     * Going private drops the token, so links shared before stop working.
     */
    public static function change(Tournament|OpenPlaySession $event, string $visibility): void
    {
        $token = $event->getAttributes()['share_token'] ?? null;

        $event->forceFill([
            'visibility' => $visibility,
            ...($event instanceof OpenPlaySession ? ['access' => $visibility] : []),
            'share_token' => match (true) {
                $visibility === 'private' => null,
                $visibility === 'unlisted' && blank($token) => Str::random(48),
                default => $token,
            },
        ])->save();
    }

    /**
     * What the host picked while setting a session up. A members-only session
     * open to everyone is still listed, with its live board kept private.
     */
    public static function choose(OpenPlaySession $session, string $visibility): void
    {
        self::change($session, $session->members_only && $visibility === 'public' ? 'private' : $visibility);
        $session->forceFill(['access' => $visibility])->save();
    }

    /** Everyone in it, and people waiting for the host's answer or holding a whistle. */
    public static function isKnownToSession(OpenPlaySession $session, ?int $viewerId): bool
    {
        return $viewerId !== null && (self::isInSession($session, $viewerId)
            || $session->participants()->where('user_id', $viewerId)->whereNotIn('status', OpenPlayParticipant::OUT)->exists()
            || UmpireAssignment::query()
                ->where('event_type', UmpireAssignment::EVENT_OPEN_PLAY)
                ->where('event_id', $session->id)
                ->where('user_id', $viewerId)
                ->exists());
    }

    /**
     * @param  list<string>  $roles
     */
    private static function clubsRunBy(int $userId, array $roles): QueryBuilder
    {
        return DB::table('club_members')
            ->where('user_id', $userId)
            ->whereIn('role', $roles)
            ->where('status', 'active')
            ->select('club_id');
    }

    private static function venuesRunBy(int $userId): QueryBuilder
    {
        return DB::table('tenant_users')
            ->join('roles', 'roles.id', '=', 'tenant_users.role_id')
            ->where('tenant_users.user_id', $userId)
            ->where('tenant_users.status', 'active')
            ->whereIn('roles.name', ['owner', 'staff'])
            ->select('tenant_users.tenant_id');
    }

    private static function invitesTo(QueryBuilder $query, string $type, string $idColumn, string $accessColumn, int $userId): void
    {
        $query->select(DB::raw(1))
            ->from('event_invites')
            ->where('event_invites.event_type', $type)
            ->whereColumn('event_invites.event_id', $idColumn)
            ->where('event_invites.user_id', $userId)
            ->where(fn (QueryBuilder $counts): QueryBuilder => $counts
                ->where('event_invites.source', EventInvite::SOURCE_INVITE)
                ->orWhere($accessColumn, 'unlisted'));
    }

    private static function isPlatformAdmin(int $viewerId): bool
    {
        $viewer = User::query()->find($viewerId);

        return $viewer !== null && ($viewer->isAdmin() || $viewer->isSysadmin());
    }
}
