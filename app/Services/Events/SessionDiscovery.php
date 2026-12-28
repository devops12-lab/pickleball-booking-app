<?php

namespace App\Services\Events;

use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Support\Events\EventFilters;
use App\Support\EventVisibility;
use Illuminate\Database\Eloquent\Builder;

/**
 * Finds open play sessions. The same rules as `Contract::openPlayStatus` and
 * `Contract::canManageOpenPlay`, as conditions the database can count.
 */
class SessionDiscovery
{
    /** @var list<string> */
    public const array SCOPES = ['upcoming', 'joined', 'hosted', 'past'];

    /** @var list<string> */
    public const array LEVELS = ['all', 'beginner', 'novice', 'intermediate', 'advanced', 'pro'];

    /** @var list<string> */
    public const array FORMATS = ['fair_queue', 'fifo', 'random_fair', 'random', 'winners_stay', 'winners_vs_winners', 'king_of_court', 'round_robin', 'skill_based'];

    /** Statuses the clock never finishes; anything else is over once its end has passed. */
    private const array ENDED_BY_HAND = ['draft', 'pending_approval', 'rejected', 'cancelled', 'completed', 'live', 'in_progress', 'ready', 'paused', 'completing'];

    /**
     * @param  array{level?: string|null, format?: string|null, play_mode?: string|null}  $only
     * @return Builder<OpenPlaySession>
     */
    public function query(string $scope, ?int $viewerId, EventFilters $filters, array $only = [], ?int $tenantId = null): Builder
    {
        $query = OpenPlaySession::query()
            ->when($tenantId !== null, fn (Builder $q): Builder => $q->where('open_play_sessions.tenant_id', $tenantId));

        $this->scope($query, $scope, $viewerId);

        if (filled($only['level'] ?? null)) {
            $this->level($query, (string) $only['level']);
        }

        $query
            ->when(filled($only['format'] ?? null), fn (Builder $q): Builder => $q->where(fn (Builder $format): Builder => $format
                ->where('open_play_sessions.match_format', $only['format'])
                ->when($only['format'] === 'fair_queue', fn (Builder $usual): Builder => $usual->orWhereNull('open_play_sessions.match_format'))
                ->orWhereHas('groups', fn (Builder $group): Builder => $group->where('match_format', $only['format']))))
            ->when(filled($only['play_mode'] ?? null), fn (Builder $q): Builder => $q->where(fn (Builder $mode): Builder => $mode
                ->where('open_play_sessions.play_mode', $only['play_mode'])
                ->when($only['play_mode'] === 'doubles', fn (Builder $usual): Builder => $usual->orWhereNull('open_play_sessions.play_mode'))))
            ->when($filters->price === 'free', fn (Builder $q): Builder => $q->where(fn (Builder $fee): Builder => $fee->whereNull('open_play_sessions.fee')->orWhere('open_play_sessions.fee', '<=', 0)))
            ->when($filters->price === 'paid', fn (Builder $q): Builder => $q->where('open_play_sessions.fee', '>', 0));

        if ($filters->hasSpots) {
            $taken = OpenPlayParticipant::query()
                ->selectRaw('count(*)')
                ->whereColumn('open_play_session_id', 'open_play_sessions.id')
                ->where(fn (Builder $row): Builder => $row
                    ->whereIn('status', OpenPlayParticipant::SEATED)
                    ->orWhere(fn (Builder $held): Builder => $held->where('status', 'waitlisted')->whereNotNull('offer_expires_at')));

            $query->where('open_play_sessions.max_participants', '>', $taken);
        }

        if ($filters->search !== '') {
            $this->search($query, $filters);
        }

        $filters->dates($query, 'open_play_sessions');
        $filters->place($query, 'open_play_sessions', 'open_play', 'open_play_sessions.tenant_id');
        $filters->order($query, 'open_play_sessions');

        return $query;
    }

    private function scope(Builder $query, string $scope, ?int $viewerId): void
    {
        $now = now();

        if ($scope === 'upcoming') {
            $query->where(fn (Builder $open): Builder => $open
                ->whereNotIn('open_play_sessions.status', ['draft', 'pending_approval', 'rejected', 'cancelled', 'completed'])
                ->orWhere(fn (Builder $asking): Builder => $asking
                    ->where('open_play_sessions.court_request_status', 'pending')
                    ->where('open_play_sessions.status', '!=', 'draft')))
                ->where(fn (Builder $end): Builder => $end->whereNull('open_play_sessions.ends_at')->orWhere('open_play_sessions.ends_at', '>', $now));
            EventVisibility::limitSessions($query, $viewerId);

            return;
        }

        if ($viewerId === null) {
            $query->whereRaw('1 = 0');

            return;
        }

        $joined = fn (Builder $q): Builder => $q->whereHas('participants', fn (Builder $people): Builder => $people
            ->where('user_id', $viewerId)
            ->whereNotIn('status', OpenPlayParticipant::OUT));
        $run = fn (Builder $q): Builder => EventVisibility::sessionsRunBy($q, $viewerId);
        // Finished: marked so, or published and past its end without being started.
        $finished = fn (Builder $q): Builder => $q
            ->where('open_play_sessions.status', 'completed')
            ->orWhere(fn (Builder $late): Builder => $late
                ->whereNotIn('open_play_sessions.status', self::ENDED_BY_HAND)
                ->whereNotNull('open_play_sessions.ends_at')
                ->where('open_play_sessions.ends_at', '<=', $now));

        if ($scope === 'past') {
            $query->where($finished)
                ->where('open_play_sessions.ends_at', '<=', $now)
                ->where('open_play_sessions.ends_at', '>=', $now->copy()->subDays(90))
                ->where(fn (Builder $mine): Builder => $mine->where($joined)->orWhere($run));

            return;
        }

        $query->whereNot($finished)->where($scope === 'hosted' ? $run : $joined);

        if ($scope === 'joined') {
            $query->whereNotIn('open_play_sessions.status', ['draft', 'rejected']);
        }
    }

    /** A session for everyone matches any level, and so does one with a group for it. */
    private function level(Builder $query, string $level): void
    {
        $query->where(fn (Builder $open): Builder => $open
            ->whereNull('open_play_sessions.skill_level')
            ->orWhereIn('open_play_sessions.skill_level', ['', 'all', $level])
            ->orWhereHas('groups', fn (Builder $group): Builder => $group->whereJsonContains('levels', $level)));
    }

    private function search(Builder $query, EventFilters $filters): void
    {
        $text = $filters->search;
        $named = function (string ...$columns) use ($filters, $text): callable {
            return fn (Builder $q): Builder => $q->where(function (Builder $any) use ($columns, $filters, $text): void {
                foreach ($columns as $column) {
                    $filters->orLike($any, $column, $text);
                }
            });
        };

        $query->where(function (Builder $any) use ($filters, $text, $named): void {
            $filters->orLike($any, 'open_play_sessions.title', $text);
            $filters->orLike($any, 'open_play_sessions.description', $text);
            $any->orWhereHas('host', $named('name'))
                ->orWhereHas('externalVenue', $named('name', 'city'))
                ->orWhereHas('tenant', $named('name'))
                ->orWhereHas('tenant.venueProfile', $named('city'))
                ->orWhere(fn (Builder $club): Builder => $club
                    ->where('open_play_sessions.organizer_type', 'community')
                    ->whereHas('organizerClub', $named('name')));
        });
    }
}
