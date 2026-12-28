<?php

namespace App\Services\Events;

use App\Models\Tournament;
use App\Models\TournamentCategory;
use App\Models\TournamentParticipant;
use App\Support\Events\EventFilters;
use App\Support\EventVisibility;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** Finds tournaments, with everything counted in the database. */
class TournamentDiscovery
{
    private const array RUNNING = ['in_progress', 'live'];

    /**
     * @param  array{status?: string|null, format?: string|null, match_type?: string|null, level?: string|null, hosted?: bool}  $only
     * @return Builder<Tournament>
     */
    public function query(?int $viewerId, EventFilters $filters, array $only = []): Builder
    {
        $query = Tournament::query();
        $this->status($query, (string) ($only['status'] ?? ''));

        if ($only['hosted'] ?? false) {
            $query->where(fn (Builder $run): Builder => $viewerId === null
                ? $run->whereRaw('1 = 0')
                : EventVisibility::tournamentsRunBy($run, $viewerId));
        } else {
            EventVisibility::limitTournaments($query, $viewerId);
        }

        // With divisions, each one has the format, side and levels; without, the tournament has.
        foreach (['format', 'match_type'] as $field) {
            if (filled($only[$field] ?? null)) {
                $query->where(fn (Builder $any): Builder => $any
                    ->where(fn (Builder $one): Builder => $one->whereDoesntHave('divisions')->where("tournaments.{$field}", $only[$field]))
                    ->orWhereHas('divisions', fn (Builder $division): Builder => $division->where($field, $only[$field])));
            }
        }

        if (filled($only['level'] ?? null)) {
            $query->where(fn (Builder $any): Builder => $any
                ->whereDoesntHave('divisions')
                ->orWhereHas('divisions', fn (Builder $division): Builder => $division
                    ->where(fn (Builder $levels): Builder => $levels
                        ->whereNull('levels')
                        ->orWhereJsonLength('levels', 0)
                        ->orWhereJsonContains('levels', $only['level']))));
        }

        $this->price($query, $filters->price);

        if ($filters->hasSpots) {
            $this->openSpots($query);
        }

        if ($filters->search !== '') {
            $this->search($query, $filters);
        }

        $filters->dates($query, 'tournaments');
        $filters->place($query, 'tournaments', 'tournament', 'coalesce(tournaments.venue_id, tournaments.tenant_id)');
        $filters->order($query, 'tournaments');

        return $query;
    }

    /**
     * How many there are at each stage, for the tabs over the list.
     *
     * @param  array{format?: string|null, match_type?: string|null, level?: string|null, hosted?: bool}  $only
     * @return array{registration: int, in_progress: int, completed: int}
     */
    public function counts(?int $viewerId, EventFilters $filters, array $only = []): array
    {
        $count = fn (string $status): int => $this->query($viewerId, $filters, [...$only, 'status' => $status])->count();

        return [
            'registration' => $count('registration'),
            'in_progress' => $count('in_progress'),
            'completed' => $count('completed'),
        ];
    }

    /** `CompetitionView::status` reads anything it doesn't know as open for registration. */
    private function status(Builder $query, string $status): void
    {
        match ($status) {
            'in_progress' => $query->whereIn('tournaments.status', self::RUNNING),
            'completed', 'cancelled' => $query->where('tournaments.status', $status),
            'registration' => $query->where(fn (Builder $open): Builder => $open
                ->whereNull('tournaments.status')
                ->orWhereNotIn('tournaments.status', [...self::RUNNING, 'completed', 'cancelled'])),
            default => $query->where(fn (Builder $any): Builder => $any
                ->whereNull('tournaments.status')
                ->orWhere('tournaments.status', '!=', 'cancelled')),
        };
    }

    /** Paid when any way in costs money, free when at least one doesn't. */
    private function price(Builder $query, ?string $price): void
    {
        if ($price === null) {
            return;
        }

        $sign = $price === 'free' ? '<=' : '>';

        $query->where(fn (Builder $any): Builder => $any
            ->where(fn (Builder $one): Builder => $one
                ->whereDoesntHave('divisions')
                ->whereRaw("coalesce(tournaments.entry_fee, 0) {$sign} 0"))
            ->orWhereHas('divisions', fn (Builder $division): Builder => $division
                ->whereRaw("coalesce(tournament_categories.entry_fee, tournaments.entry_fee, 0) {$sign} 0")));
    }

    private function openSpots(Builder $query): void
    {
        $entries = fn (): Builder => TournamentParticipant::query()
            ->selectRaw('count(*)')
            ->where(fn (Builder $in): Builder => $in->whereNull('status')->orWhere('status', '!=', 'withdrawn'));

        // The same size `CompetitionView::capacity` and `Divisions::capacity` work out.
        $size = 'case when coalesce(tournaments.capacity, 0) > coalesce(tournaments.max_teams, 0) then coalesce(tournaments.capacity, 0) else coalesce(tournaments.max_teams, 0) end';

        $query->where(fn (Builder $any): Builder => $any
            ->where(fn (Builder $one): Builder => $one
                ->whereDoesntHave('divisions')
                ->where(DB::raw("({$size})"), '>', $entries()->whereColumn('tournament_id', 'tournaments.id')))
            ->orWhereHas('divisions', fn (Builder $division): Builder => $division
                ->where(fn (Builder $open): Builder => $open->whereNull('tournament_categories.status')->orWhere('tournament_categories.status', '!=', 'cancelled'))
                ->where('tournament_categories.capacity', '>', $entries()->whereColumn('tournament_category_id', (new TournamentCategory)->getTable().'.id'))));
    }

    private function search(Builder $query, EventFilters $filters): void
    {
        $text = $filters->search;
        $named = fn (string $column): callable => fn (Builder $q): Builder => $q
            ->where(fn (Builder $any) => $filters->orLike($any, $column, $text));

        $query->where(function (Builder $any) use ($filters, $text, $named): void {
            $filters->orLike($any, 'tournaments.name', $text);
            $any->orWhereHas('tenant', $named('name'))
                ->orWhereHas('venue', $named('name'))
                ->orWhereHas('venue.venueProfile', $named('city'))
                ->orWhereHas('externalVenue', $named('name'))
                ->orWhereHas('externalVenue', $named('city'))
                ->orWhereHas('organizer', $named('name'));
        });
    }
}
