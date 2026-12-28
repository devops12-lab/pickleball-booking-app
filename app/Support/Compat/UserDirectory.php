<?php

namespace App\Support\Compat;

use App\Models\Club;
use App\Models\GeoLocation;
use App\Models\OpenPlaySession;
use App\Models\PlayerStatistic;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\Tournament;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The Admin's user lists, one per kind of account: players, venue owners with
 * their staff, and organizers. Search, filters, sorting and pages all run in
 * the database, so no list loads every account.
 */
class UserDirectory
{
    public const TABS = ['players', 'owners', 'organizers'];

    public const SORTS = ['name', 'newest', 'oldest', 'last_active'];

    public const PAGE_SIZE = 20;

    /** Everything a venue row reads, loaded with the page instead of per venue. */
    private const VENUE_WITH = [
        'venueProfile', 'subscription.plan', 'subscription.invoices',
        'subscription.tenant.tenantUsers.role', 'subscription.tenant.tenantUsers.user',
    ];

    /** Open play statuses that are over or never ran. */
    private const ENDED_SESSIONS = ['completed', 'cancelled', 'rejected', 'draft'];

    /** Tournament statuses that are over. */
    private const ENDED_TOURNAMENTS = ['completed', 'cancelled'];

    /**
     * @param  array<string, mixed>  $filters
     */
    public static function page(string $tab, array $filters, int $page): LengthAwarePaginator
    {
        $query = self::base($filters);

        match ($tab) {
            'players' => self::players($query, $filters),
            'owners' => self::owners($query, $filters),
            default => self::organizers($query, $filters),
        };

        match ($filters['sort'] ?? 'name') {
            'newest' => $query->orderByDesc('users.created_at')->orderByDesc('users.id'),
            'oldest' => $query->orderBy('users.created_at')->orderBy('users.id'),
            // People who were never active go last.
            'last_active' => $query->orderByRaw('users.last_active_at IS NULL')->orderByDesc('users.last_active_at')->orderBy('users.id'),
            default => $query->orderBy('users.name')->orderBy('users.id'),
        };

        return $query->paginate(self::PAGE_SIZE, ['users.*'], 'page', $page);
    }

    /**
     * @param  Collection<int, User>  $users
     * @return list<array<string, mixed>>
     */
    public static function rows(string $tab, Collection $users): array
    {
        return match ($tab) {
            'players' => self::playerRows($users),
            'owners' => self::ownerRows($users),
            default => self::organizerRows($users),
        };
    }

    /**
     * Everything an Admin sees on one account beyond the basics: what they
     * played, booked, run and pay for.
     *
     * @return array<string, mixed>
     */
    public static function detail(User $user): array
    {
        $user->loadMissing(['playerProfile', 'statistics', 'tenantUsers.role', 'tenantUsers.tenant']);

        return [
            'last_active_at' => $user->last_active_at?->toIso8601String(),
            'registered_at' => $user->created_at?->toIso8601String(),
            'email_verified_at' => $user->email_verified_at?->toIso8601String(),
            'player' => $user->playerProfile === null ? null : self::playerDetail($user),
            'owned_venues' => self::venueDetails($user),
            'staff_at' => self::staffPlaces($user),
            'organizer' => $user->isOrganizer() ? self::organizerDetail($user) : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<User>
     */
    private static function base(array $filters): Builder
    {
        $query = User::query()
            ->where(fn (Builder $q): Builder => $q->whereNull('users.account_status')->orWhere('users.account_status', '!=', 'deleted'));

        $search = mb_strtolower(trim((string) ($filters['q'] ?? '')));

        if ($search !== '') {
            $digits = preg_replace('/\D/', '', $search) ?? '';
            $query->where(function (Builder $q) use ($search, $digits): void {
                $q->whereRaw('LOWER(users.name) LIKE ?', ['%'.$search.'%'])
                    ->orWhereRaw('LOWER(users.email) LIKE ?', ['%'.$search.'%']);

                if (strlen($digits) >= 4) {
                    $q->orWhere('users.phone', 'like', '%'.$digits.'%');
                }
            });
        }

        match ($filters['status'] ?? null) {
            'suspended' => $query->where(fn (Builder $q): Builder => self::suspended($q)),
            'unverified' => $query->whereNot(fn (Builder $q): Builder => self::suspended($q))->whereNull('users.email_verified_at'),
            'active' => $query->whereNot(fn (Builder $q): Builder => self::suspended($q))->whereNotNull('users.email_verified_at'),
            default => null,
        };

        match ($filters['verified'] ?? null) {
            'yes' => $query->whereNotNull('users.email_verified_at'),
            'no' => $query->whereNull('users.email_verified_at'),
            default => null,
        };

        if (! empty($filters['registered_from'])) {
            $query->where('users.created_at', '>=', $filters['registered_from'].' 00:00:00');
        }

        if (! empty($filters['registered_to'])) {
            $query->where('users.created_at', '<=', $filters['registered_to'].' 23:59:59');
        }

        // Admin accounts have their own list.
        return $query->whereDoesntHave('tenantUsers', fn (Builder $tu): Builder => $tu
            ->where('status', 'active')
            ->whereHas('role', fn (Builder $role): Builder => $role->whereIn('name', ['admin', 'sysadmin'])));
    }

    /**
     * @param  Builder<User>  $q
     * @return Builder<User>
     */
    private static function suspended(Builder $q): Builder
    {
        return $q->where('users.account_status', 'suspended')
            ->orWhereHas('suspensions', fn (Builder $s): Builder => $s->whereNull('lifted_at'));
    }

    /**
     * @param  Builder<User>  $query
     * @param  array<string, mixed>  $filters
     */
    private static function players(Builder $query, array $filters): void
    {
        $query->whereHas('playerProfile');

        $location = mb_strtolower(trim((string) ($filters['location'] ?? '')));

        if ($location !== '') {
            // A barangay, or any barangay in a city, whose name matches.
            $cities = GeoLocation::query()->where('level', 'city')->whereRaw('LOWER(name) LIKE ?', ['%'.$location.'%'])->select('id');
            $barangays = GeoLocation::query()
                ->where('level', 'barangay')
                ->where(fn (Builder $q): Builder => $q->whereRaw('LOWER(name) LIKE ?', ['%'.$location.'%'])->orWhereIn('parent_id', $cities))
                ->select('id');
            $query->whereHas('playerProfile', fn (Builder $p): Builder => $p->whereIn('barangay_id', $barangays));
        }

        if ($club = self::text($filters['club'] ?? null)) {
            $query->whereHas('clubMemberships', fn (Builder $m): Builder => $m
                ->where('status', 'active')
                ->whereHas('club', fn (Builder $c): Builder => $c->whereRaw('LOWER(name) LIKE ?', ['%'.$club.'%'])));
        }
    }

    /**
     * @param  Builder<User>  $query
     * @param  array<string, mixed>  $filters
     */
    private static function owners(Builder $query, array $filters): void
    {
        $owned = fn (Builder $tu): Builder => $tu
            ->where('status', 'active')
            ->whereHas('role', fn (Builder $role): Builder => $role->where('name', 'owner'))
            ->whereHas('tenant', fn (Builder $t): Builder => $t->where('slug', '!=', 'platform-admin'));

        $query->whereHas('tenantUsers', $owned);

        if ($venue = self::text($filters['club'] ?? null)) {
            $query->whereHas('tenantUsers', fn (Builder $tu): Builder => $owned($tu)
                ->whereHas('tenant', fn (Builder $t): Builder => $t->whereRaw('LOWER(name) LIKE ?', ['%'.$venue.'%'])));
        }

        $plan = self::text($filters['plan'] ?? null);
        $status = $filters['subscription_status'] ?? null;

        if ($plan !== null || $status !== null) {
            $query->whereHas('tenantUsers', fn (Builder $tu): Builder => $owned($tu)
                ->whereHas('tenant.subscription', function (Builder $s) use ($plan, $status): void {
                    if ($plan !== null) {
                        $s->whereHas('plan', fn (Builder $p): Builder => $p->where('slug', $plan));
                    }

                    if ($status !== null) {
                        $s->whereIn('status', $status === 'cancelled' ? ['cancelled', 'canceled'] : [$status]);
                    }
                }));
        }
    }

    /**
     * @param  Builder<User>  $query
     * @param  array<string, mixed>  $filters
     */
    private static function organizers(Builder $query, array $filters): void
    {
        $query->where(fn (Builder $q): Builder => $q
            ->where('users.organizer_status', 'approved')
            ->orWhereHas('tenantUsers', fn (Builder $tu): Builder => $tu
                ->where('status', 'active')
                ->whereHas('role', fn (Builder $role): Builder => $role->where('name', 'organizer'))));

        if ($organization = self::text($filters['club'] ?? null)) {
            $query->whereIn('users.id', Club::query()
                ->where('status', '!=', 'deleted')
                ->whereRaw('LOWER(name) LIKE ?', ['%'.$organization.'%'])
                ->select('creator_id'));
        }
    }

    private static function text(mixed $value): ?string
    {
        $value = mb_strtolower(trim((string) $value));

        return $value === '' ? null : $value;
    }

    /**
     * @param  Collection<int, User>  $users
     * @return list<array<string, mixed>>
     */
    private static function playerRows(Collection $users): array
    {
        $users->loadMissing(['playerProfile', 'statistics', 'suspensions']);
        $chains = GeoLocation::chains($users->map(fn (User $user): ?string => $user->playerProfile?->barangay_id)->filter()->all());
        $rules = RatingRules::current();

        return $users->map(fn (User $user): array => [
            ...self::person($user),
            'location' => self::place($chains[$user->playerProfile?->barangay_id ?? ''] ?? null),
            'ratings' => [
                'singles' => self::rating($user->statistics, 'singles', $rules),
                'doubles' => self::rating($user->statistics, 'doubles', $rules),
            ],
            'record' => [
                'played' => (int) ($user->statistics?->matches_played ?? 0),
                'wins' => (int) ($user->statistics?->matches_won ?? 0),
                'losses' => (int) ($user->statistics?->matches_lost ?? 0),
            ],
        ])->values()->all();
    }

    /**
     * Owners with each venue's plan and their staff. Staff appear only here,
     * under the venue they work at, never as owners of their own.
     *
     * @param  Collection<int, User>  $users
     * @return list<array<string, mixed>>
     */
    private static function ownerRows(Collection $users): array
    {
        $users->loadMissing(['suspensions', 'tenantUsers.role']);
        $venueIds = $users->flatMap(fn (User $user): Collection => self::ownedTenantIds($user))->unique()->values();
        $venues = Tenant::query()
            ->with(self::VENUE_WITH)
            ->withCount('courts')
            ->whereIn('id', $venueIds)
            ->get()
            ->keyBy('id');
        $staff = self::staffAt($venueIds);

        return $users->map(function (User $user) use ($venues, $staff): array {
            $owned = self::ownedTenantIds($user)->map(fn (int $id) => $venues->get($id))->filter()->values();
            $people = $owned->flatMap(fn (Tenant $venue): Collection => $staff->get($venue->id, collect()))->values();

            return [
                ...self::person($user),
                'venues' => $owned->map(fn (Tenant $venue): array => [
                    'id' => (string) $venue->id,
                    'name' => (string) $venue->name,
                    'slug' => (string) $venue->slug,
                    'status' => AdminView::venueStatus($venue),
                    'courts' => (int) $venue->courts_count,
                    'staff' => $staff->get($venue->id, collect())->count(),
                    'subscription' => self::subscriptionSummary($venue),
                ])->all(),
                'totals' => [
                    'venues' => $owned->count(),
                    'courts' => (int) $owned->sum('courts_count'),
                    'staff' => $people->count(),
                ],
                'staff' => $people->all(),
            ];
        })->values()->all();
    }

    /**
     * @param  Collection<int, User>  $users
     * @return list<array<string, mixed>>
     */
    private static function organizerRows(Collection $users): array
    {
        $users->loadMissing(['suspensions']);
        $ids = $users->pluck('id');
        $clubs = Club::query()->whereIn('creator_id', $ids)->where('status', '!=', 'deleted')->orderBy('name')->get()->groupBy('creator_id');
        $sessions = self::countsBy(OpenPlaySession::query()->whereIn('host_id', $ids), 'host_id', fn (Builder $q): Builder => self::activeSessions($q));
        $tournaments = self::countsBy(Tournament::query()->whereIn('organizer_id', $ids), 'organizer_id', fn (Builder $q): Builder => $q->whereNotIn('status', self::ENDED_TOURNAMENTS));

        return $users->map(function (User $user) use ($clubs, $sessions, $tournaments): array {
            $own = $clubs->get($user->id, collect());
            $session = $sessions[$user->id] ?? ['total' => 0, 'active' => 0];
            $tournament = $tournaments[$user->id] ?? ['total' => 0, 'active' => 0];

            return [
                ...self::person($user),
                'organization' => $own->first()?->name,
                'clubs' => $own->count(),
                'events' => [
                    'total' => $session['total'] + $tournament['total'],
                    'active_open_play' => $session['active'],
                    'active_tournaments' => $tournament['active'],
                ],
                // Organizers have no plans yet; see the plan's decision 4.
                'subscription' => null,
            ];
        })->values()->all();
    }

    /**
     * @param  Builder<covariant \Illuminate\Database\Eloquent\Model>  $query
     * @return array<int, array{total: int, active: int}>
     */
    private static function countsBy(Builder $query, string $column, callable $active): array
    {
        $totals = (clone $query)->toBase()->selectRaw("{$column} as owner_id, count(*) as total")->groupBy($column)->pluck('total', 'owner_id');
        $running = $active(clone $query)->toBase()->selectRaw("{$column} as owner_id, count(*) as total")->groupBy($column)->pluck('total', 'owner_id');

        return $totals->mapWithKeys(fn ($total, $id): array => [
            (int) $id => ['total' => (int) $total, 'active' => (int) ($running[$id] ?? 0)],
        ])->all();
    }

    /**
     * @param  Builder<OpenPlaySession>  $query
     * @return Builder<OpenPlaySession>
     */
    private static function activeSessions(Builder $query): Builder
    {
        return $query->whereNotIn('status', self::ENDED_SESSIONS)
            ->where(fn (Builder $q): Builder => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()));
    }

    /**
     * @return array<string, mixed>
     */
    private static function person(User $user): array
    {
        return [
            'id' => (string) $user->id,
            'name' => (string) $user->name,
            'email' => (string) $user->email,
            'phone' => $user->phone,
            'avatar_url' => Contract::avatarUrl($user->avatar),
            // Admin accounts are never in these lists, so no role check is needed.
            'avatar_style' => Contract::normalizeGender($user->gender),
            'status' => AdminView::userStatus($user),
            'verified' => $user->email_verified_at !== null,
            'registered_at' => $user->created_at?->toIso8601String(),
            'last_active_at' => $user->last_active_at?->toIso8601String(),
        ];
    }

    /**
     * @param  array<string, int>  $rules
     * @return array<string, mixed>
     */
    private static function rating(?PlayerStatistic $stat, string $type, array $rules): array
    {
        $games = (int) ($stat?->{$type.'_matches'} ?? 0);

        return [
            'rating' => (int) round((float) ($stat?->{$type.'_rating'} ?? $stat?->current_rating ?? $rules['initial'])),
            'matches' => $games,
            'wins' => (int) ($stat?->{$type.'_wins'} ?? 0),
            'losses' => (int) ($stat?->{$type.'_losses'} ?? 0),
            'status' => RatingRules::status($games, $rules),
        ];
    }

    /**
     * @param  array<string, GeoLocation>|null  $chain
     */
    private static function place(?array $chain): ?string
    {
        return $chain === null ? null : $chain['city']->name.', '.$chain['province']->name;
    }

    /**
     * @return Collection<int, int>
     */
    private static function ownedTenantIds(User $user): Collection
    {
        return $user->tenantUsers
            ->filter(fn (TenantUser $row): bool => $row->status === 'active' && $row->role?->name === 'owner')
            ->pluck('tenant_id')
            ->map(fn ($id): int => (int) $id)
            ->values();
    }

    /**
     * The staff at each venue, without the owners themselves.
     *
     * @param  Collection<int, int>  $venueIds
     * @return Collection<int, Collection<int, array<string, mixed>>>
     */
    private static function staffAt(Collection $venueIds): Collection
    {
        if ($venueIds->isEmpty()) {
            return collect();
        }

        return TenantUser::query()
            ->with(['user.suspensions', 'tenant'])
            ->whereIn('tenant_id', $venueIds)
            ->whereHas('role', fn (Builder $role): Builder => $role->where('name', 'staff'))
            ->whereHas('user', fn (Builder $u): Builder => $u->where('account_status', '!=', 'deleted'))
            ->orderBy('id')
            ->get()
            ->groupBy('tenant_id')
            ->map(fn (Collection $rows): Collection => $rows->map(fn (TenantUser $row): array => [
                'id' => (string) $row->user_id,
                'name' => (string) $row->user?->name,
                'email' => (string) $row->user?->email,
                'venue' => ['id' => (string) $row->tenant_id, 'name' => (string) $row->tenant?->name],
                'staff_role' => (string) ($row->staff_role ?: 'frontdesk'),
                'status' => $row->status === 'active' ? AdminView::userStatus($row->user) : 'removed',
                'registered_at' => $row->user?->created_at?->toIso8601String(),
                'last_active_at' => $row->user?->last_active_at?->toIso8601String(),
            ])->values());
    }

    /**
     * A venue's plan in one glance: name, status, trial, dates and days left.
     *
     * @return array<string, mixed>|null
     */
    private static function subscriptionSummary(Tenant $venue): ?array
    {
        $subscription = $venue->subscription;

        if ($subscription === null) {
            return null;
        }

        $row = BillingView::subscriptionRow($subscription);
        $ends = $subscription->current_period_end ?? $subscription->ends_at ?? $subscription->trial_ends_at;
        $lastPaid = $subscription->invoices->where('status', 'paid')->sortByDesc('paid_at')->first();

        return [
            'id' => $row['id'],
            'plan' => $row['plan'],
            'status' => $row['status'],
            'billing_interval' => $row['billing_interval'],
            'trial_ends_at' => $row['trial_ends_at'],
            'starts_at' => $subscription->starts_at?->toIso8601String(),
            'ends_at' => $ends?->toIso8601String(),
            'days_left' => $ends === null ? null : max(0, (int) now()->startOfDay()->diffInDays($ends->copy()->startOfDay(), false)),
            // Renewal is by hand: CourtFlex issues an invoice and the owner pays it.
            'renews' => ! in_array($row['status'], ['cancelled', 'expired'], true) && $subscription->cancelled_at === null,
            'amount_due' => $row['amount_due'],
            'overdue' => $row['overdue'],
            'last_paid_at' => $lastPaid?->paid_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function playerDetail(User $user): array
    {
        $rules = RatingRules::current();
        $chain = GeoLocation::chain($user->playerProfile?->barangay_id);
        $matches = AccountHistory::recentMatches((int) $user->id);

        return [
            'location' => self::place($chain),
            'ratings' => [
                'singles' => self::rating($user->statistics, 'singles', $rules),
                'doubles' => self::rating($user->statistics, 'doubles', $rules),
            ],
            'record' => [
                'played' => (int) ($user->statistics?->matches_played ?? 0),
                'wins' => (int) ($user->statistics?->matches_won ?? 0),
                'losses' => (int) ($user->statistics?->matches_lost ?? 0),
            ],
            'matches' => $matches,
            'rating_history' => AccountHistory::ratingHistory((int) $user->id),
            'bookings' => AccountHistory::bookings((int) $user->id),
            'open_play' => AccountHistory::openPlay((int) $user->id),
            'tournaments' => AccountHistory::tournaments((int) $user->id),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function venueDetails(User $user): array
    {
        $ids = self::ownedTenantIds($user);

        if ($ids->isEmpty()) {
            return [];
        }

        $staff = self::staffAt($ids);

        return Tenant::query()
            ->with(self::VENUE_WITH)
            ->withCount('courts')
            ->whereIn('id', $ids)
            ->orderBy('name')
            ->get()
            ->map(fn (Tenant $venue): array => [
                'id' => (string) $venue->id,
                'name' => (string) $venue->name,
                'slug' => (string) $venue->slug,
                'status' => AdminView::venueStatus($venue),
                'courts' => (int) $venue->courts_count,
                'staff' => $staff->get($venue->id, collect())->all(),
                'subscription' => self::subscriptionSummary($venue),
                'plan_features' => $venue->subscription?->plan === null ? null : BillingView::plan($venue->subscription->plan),
                'payments' => $venue->subscription === null ? [] : $venue->subscription->invoices
                    ->sortByDesc('created_at')
                    ->take(12)
                    ->map(fn ($invoice): array => BillingView::invoice($invoice))
                    ->values()
                    ->all(),
            ])
            ->all();
    }

    /**
     * Where a staff member works, who owns it and what they can do there.
     *
     * @return list<array<string, mixed>>
     */
    private static function staffPlaces(User $user): array
    {
        $rows = $user->tenantUsers->filter(fn (TenantUser $row): bool => $row->role?->name === 'staff' && $row->tenant !== null);

        if ($rows->isEmpty()) {
            return [];
        }

        $owners = TenantUser::query()
            ->with('user')
            ->whereIn('tenant_id', $rows->pluck('tenant_id'))
            ->where('status', 'active')
            ->whereHas('role', fn (Builder $role): Builder => $role->where('name', 'owner'))
            ->get()
            ->keyBy('tenant_id');
        $permissions = $user->userPermissions()->with('permission')->where('is_revoked', false)->get()->groupBy('tenant_id');

        return $rows->map(fn (TenantUser $row): array => [
            'venue' => ['id' => (string) $row->tenant_id, 'name' => (string) $row->tenant->name, 'slug' => (string) $row->tenant->slug],
            'owner' => ($owner = $owners->get($row->tenant_id)?->user) === null ? null : ['id' => (string) $owner->id, 'name' => (string) $owner->name],
            'staff_role' => (string) ($row->staff_role ?: 'frontdesk'),
            'status' => (string) $row->status,
            'permissions' => $permissions->get($row->tenant_id, collect())
                ->map(fn ($grant): string => (string) ($grant->permission?->name ?? ''))
                ->filter()
                ->values()
                ->all(),
        ])->values()->all();
    }

    /**
     * @return array<string, mixed>
     */
    private static function organizerDetail(User $user): array
    {
        $sessions = OpenPlaySession::query()->where('host_id', $user->id);
        $tournaments = Tournament::query()->where('organizer_id', $user->id);

        return [
            'clubs' => Club::query()->where('creator_id', $user->id)->where('status', '!=', 'deleted')->orderBy('name')->get()
                ->map(fn (Club $club): array => ['id' => (string) $club->id, 'name' => (string) $club->name, 'status' => AdminView::clubStatus($club)])
                ->all(),
            'events' => [
                'open_play' => (clone $sessions)->count(),
                'tournaments' => (clone $tournaments)->count(),
                'active_open_play' => self::activeSessions(clone $sessions)->count(),
                'active_tournaments' => (clone $tournaments)->whereNotIn('status', self::ENDED_TOURNAMENTS)->count(),
            ],
            'upcoming' => AccountHistory::upcomingEvents((int) $user->id),
            'open_play_history' => AccountHistory::hostedSessions((int) $user->id),
            'tournament_history' => AccountHistory::organizedTournaments((int) $user->id),
            // Organizers have no plans yet; see the plan's decision 4.
            'subscription' => null,
        ];
    }
}
