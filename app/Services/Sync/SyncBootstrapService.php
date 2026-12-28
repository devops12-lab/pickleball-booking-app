<?php

namespace App\Services\Sync;

use App\Models\Booking;
use App\Models\Club;
use App\Models\Court;
use App\Models\GameMatch;
use App\Models\MatchEvent;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Models\OpenPlayTeam;
use App\Models\Payment;
use App\Models\PlayerProfile;
use App\Models\PlayerStatistic;
use App\Models\SyncCheckpoint;
use App\Models\SyncDevice;
use App\Models\Tenant;
use App\Models\TenantSubscription;
use App\Models\TenantUser;
use App\Models\Tournament;
use App\Models\TournamentMatch;
use App\Models\UmpireAssignment;
use App\Models\User;
use App\Support\Compat\CompetitionView;
use App\Support\Compat\Contract;
use App\Support\EventVisibility;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

class SyncBootstrapService
{
    public function __construct(
        private readonly SyncChangeTracker $tracker,
    ) {}

    /**
     * Build a role- and permission-scoped initial offline dataset.
     * Never downloads the entire production database to a device.
     *
     * @return array<string, mixed>
     */
    /**
     * Who may download an event in full for offline use: the people who run it, the venue's
     * staff, its players and its assigned umpires. Not everyone who can see its public page.
     */
    public function canPrepare(User $user, OpenPlaySession|Tournament $event): bool
    {
        $userId = (int) $user->id;

        if (UmpireAssignment::query()->forEvent($event)->where('user_id', $userId)->where('status', UmpireAssignment::STATUS_ACTIVE)->exists()) {
            return true;
        }

        if ($event instanceof OpenPlaySession) {
            return EventVisibility::isInSession($event, $userId);
        }

        return (int) $event->organizer_id === $userId
            || ($event->tenant_id !== null && CompetitionView::canManageVenue((int) $event->tenant_id, $userId))
            || $event->participants()->where(fn ($q) => $q->where('user_id', $userId)->orWhere('partner_id', $userId))->exists()
            || $user->isAdmin();
    }

    /**
     * @param  OpenPlaySession|Tournament|null  $prepare  An event to download in full for offline use, whatever
     *                                                    the date window and list limits. Checked with canPrepare() first.
     */
    public function build(User $user, string $deviceId, ?string $platform = null, ?string $appVersion = null, OpenPlaySession|Tournament|null $prepare = null): array
    {
        $this->touchDevice($user, $deviceId, $platform, $appVersion);

        $latestSequence = $this->tracker->latestSequence();
        $permissionVersion = (int) ($user->getAttributes()['version'] ?? 1);

        $memberships = TenantUser::query()
            ->with(['tenant', 'role'])
            ->where('user_id', $user->id)
            ->where('status', 'active')
            ->get();

        $tenantIds = $memberships->pluck('tenant_id')->unique()->values();
        $isAdmin = $user->hasRole('admin') || $user->hasRole('sysadmin');
        $isVenueOperator = $tenantIds->isNotEmpty();

        $windows = config('sync.bootstrap_windows', []);
        $bookingsFrom = now()->subDays((int) ($windows['bookings_past_days'] ?? 30));
        $bookingsTo = now()->addDays((int) ($windows['bookings_future_days'] ?? 90));
        $openPlayFrom = now()->subDays((int) ($windows['open_play_past_days'] ?? 14));
        $openPlayTo = now()->addDays((int) ($windows['open_play_future_days'] ?? 45));

        $bookings = $this->loadBookings($user, $tenantIds, $bookingsFrom, $bookingsTo);
        $courtIds = $bookings->pluck('court_id')->filter()->unique()->values();

        // Venue operators only need their own tenants; organizers/players get active venues for offline venue selection.
        $activeVenueIds = (! $isVenueOperator || $user->hasRole('organizer'))
            ? Tenant::query()->where('status', 'active')->limit(50)->pluck('id')
            : collect();
        $allClubTenantIds = $tenantIds->merge($activeVenueIds)->filter()->unique()->values();

        $courts = Court::query()
            ->with([
                'operatingHours',
                'priceRules',
                'blockedSchedules' => fn ($q) => $q->where('ends_at', '>=', $bookingsFrom)->where('starts_at', '<=', $bookingsTo),
            ])
            ->where(function ($query) use ($allClubTenantIds, $courtIds): void {
                if ($allClubTenantIds->isNotEmpty()) {
                    $query->whereIn('tenant_id', $allClubTenantIds);
                }
                if ($courtIds->isNotEmpty()) {
                    $query->orWhereIn('id', $courtIds);
                }
                if ($allClubTenantIds->isEmpty() && $courtIds->isEmpty()) {
                    $query->where('is_active', true)->limit(30);
                }
            })
            ->limit(250)
            ->get();

        $clubTenantIds = $allClubTenantIds->merge($courts->pluck('tenant_id'))->filter()->unique()->values();
        $clubs = $clubTenantIds->isNotEmpty()
            ? Tenant::query()->with(['venueProfile', 'subscription'])->whereIn('id', $clubTenantIds)->get()
            : collect();

        $matches = $this->loadMatches($user, $tenantIds, (int) ($windows['matches_limit'] ?? 50));
        $matchIds = $matches->pluck('id')->values();
        $scoreEvents = $matchIds->isNotEmpty()
            ? MatchEvent::query()->whereIn('match_id', $matchIds)->orderBy('match_id')->orderBy('seq')->get()
            : collect();

        $openPlaySessions = OpenPlaySession::query()
            ->with(['courts:id,name', 'host:id,name'])
            ->where(function ($query) use ($openPlayFrom, $openPlayTo, $user): void {
                $query->whereBetween('starts_at', [$openPlayFrom, $openPlayTo])
                    ->orWhere('host_id', $user->id)
                    ->orWhereHas('cohosts', fn ($people) => $people->whereKey($user->id));
            })
            ->tap(fn (Builder $query) => EventVisibility::limitSessions($query, (int) $user->id))
            ->when($isVenueOperator && ! $isAdmin, function ($query) use ($tenantIds, $user): void {
                $query->where(function ($sub) use ($tenantIds, $user): void {
                    $sub->whereIn('tenant_id', $tenantIds)
                        ->orWhere('host_id', $user->id)
                        ->orWhereHas('cohosts', fn ($people) => $people->whereKey($user->id))
                        ->orWhereHas('participants', fn ($p) => $p->where('user_id', $user->id));
                });
            })
            ->limit(80)
            ->get();

        if ($prepare instanceof OpenPlaySession && ! $openPlaySessions->contains('id', $prepare->id)) {
            $openPlaySessions->push($prepare->loadMissing(['courts:id,name', 'host:id,name']));
        }

        $openPlayIds = $openPlaySessions->pluck('id')->values();
        $participants = $openPlayIds->isNotEmpty()
            ? OpenPlayParticipant::query()->with(['user:id,name'])->whereIn('open_play_session_id', $openPlayIds)->get()
            : collect();
        $openPlayMatches = $openPlayIds->isNotEmpty()
            ? OpenPlayMatch::query()->whereIn('open_play_session_id', $openPlayIds)->orderByDesc('updated_at')->limit(120)->get()
            : collect();

        // A prepared session needs every one of its matches, not only the most recent across all sessions.
        if ($prepare instanceof OpenPlaySession) {
            $openPlayMatches = $openPlayMatches
                ->reject(fn (OpenPlayMatch $match): bool => (int) $match->open_play_session_id === (int) $prepare->id)
                ->concat(OpenPlayMatch::query()->where('open_play_session_id', $prepare->id)->get())
                ->values();
        }
        $openPlayTeams = $openPlayIds->isNotEmpty()
            ? OpenPlayTeam::query()->whereIn('open_play_session_id', $openPlayIds)->get()
            : collect();

        $communityClubs = Club::query()
            ->where(function ($query) use ($user, $tenantIds): void {
                $query->where('creator_id', $user->id)
                    ->orWhereHas('members', fn ($m) => $m->where('user_id', $user->id));
                if ($tenantIds->isNotEmpty()) {
                    $query->orWhereIn('tenant_id', $tenantIds);
                }
            })
            ->limit(50)
            ->get();

        $playerProfile = PlayerProfile::query()->where('user_id', $user->id)->first();

        $tournaments = Tournament::query()
            ->with(['participants:id,tournament_id,user_id,partner_id,team_name,seed,status'])
            ->when(! $isAdmin, function ($query) use ($tenantIds, $user): void {
                $query->where(function ($sub) use ($tenantIds, $user): void {
                    if ($tenantIds->isNotEmpty()) {
                        $sub->whereIn('tenant_id', $tenantIds);
                    }
                    $sub->orWhere('organizer_id', $user->id)
                        ->orWhere(fn ($open) => $open
                            ->whereIn('status', ['open', 'in_progress'])
                            ->where('visibility', 'public'));
                });
            })
            ->orderByDesc('updated_at')
            ->limit(40)
            ->get();

        if ($prepare instanceof Tournament && ! $tournaments->contains('id', $prepare->id)) {
            $tournaments->push($prepare->loadMissing(['participants:id,tournament_id,user_id,partner_id,team_name,seed,status']));
        }

        $tournamentIds = $tournaments->pluck('id')->values();
        $tournamentMatches = $tournamentIds->isNotEmpty()
            ? TournamentMatch::query()->whereIn('tournament_id', $tournamentIds)->get()
            : collect();

        // Only ranked players, so the offline list matches the boards.
        $rankings = PlayerStatistic::query()
            ->with(['user:id,name'])
            ->ranked()
            ->orderByDesc('current_rating')
            ->limit((int) ($windows['rankings_limit'] ?? 100))
            ->get();

        // Provision authorized player directory (bounded to 300) for offline match creation & check-in.
        $players = User::query()
            ->with(['playerProfile'])
            ->where('account_status', 'active')
            ->select(['id', 'name', 'phone', 'updated_at'])
            ->orderBy('name')
            ->limit(300)
            ->get();

        $payments = Payment::query()
            ->where(function ($query) use ($user, $tenantIds): void {
                $query->where('user_id', $user->id);
                if ($tenantIds->isNotEmpty()) {
                    $query->orWhereIn('tenant_id', $tenantIds);
                }
            })
            ->orderByDesc('created_at')
            ->limit((int) ($windows['payments_limit'] ?? 50))
            ->get();

        $subscriptions = $tenantIds->isNotEmpty()
            ? TenantSubscription::query()->with(['plan'])->whereIn('tenant_id', $tenantIds)->get()
            : collect();

        SyncCheckpoint::query()->updateOrCreate(
            ['user_id' => $user->id, 'device_id' => $deviceId],
            [
                'last_sequence' => $latestSequence,
                'permission_version' => $permissionVersion,
                'last_synced_at' => now(),
            ],
        );

        return [
            'cursor' => $latestSequence,
            // What was downloaded for the event being prepared, so the device can check it has all of it.
            'prepared' => $prepare === null ? null : [
                'type' => $prepare instanceof OpenPlaySession ? 'open_play' : 'tournament',
                'id' => (string) $prepare->id,
                'updated_at' => $prepare->updated_at?->toIso8601String(),
                'matches' => $prepare instanceof OpenPlaySession
                    ? $openPlayMatches->where('open_play_session_id', $prepare->id)->count()
                    : $tournamentMatches->where('tournament_id', $prepare->id)->count(),
                'participants' => $prepare instanceof OpenPlaySession
                    ? $participants->where('open_play_session_id', $prepare->id)->count()
                    : $prepare->participants->count(),
            ],
            'server_time' => now()->toIso8601String(),
            'permission_version' => $permissionVersion,
            'offline_session_ttl_hours' => (int) config('sync.offline_session_ttl_hours', 72),
            'coverage_window' => [
                'from' => $bookingsFrom->toIso8601String(),
                'to' => $bookingsTo->toIso8601String(),
            ],
            'user' => [
                'id' => (string) $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'account_status' => $user->account_status,
                'is_organizer' => $user->hasRole('organizer'),
                'version' => $permissionVersion,
            ],
            'memberships' => $memberships->map(fn (TenantUser $m): array => [
                'tenant_id' => (string) $m->tenant_id,
                'role' => $m->role?->name,
                'staff_role' => $m->staff_role,
                'status' => $m->status,
            ])->values()->all(),
            'datasets' => [
                'clubs' => $clubs->map(function (Tenant $t): array {
                    $club = Contract::club($t);

                    return [
                        'id' => (string) $t->id,
                        'name' => $t->name,
                        'slug' => $t->slug,
                        'city' => (string) ($club['city'] ?? ''),
                        'province' => (string) ($club['province'] ?? ''),
                        'address' => (string) ($club['address'] ?? ''),
                        'timezone' => (string) ($club['timezone'] ?? 'Asia/Manila'),
                        'accepts_community_sessions' => (bool) ($t->venueProfile?->accepts_community_sessions ?? true),
                        'status' => (string) ($club['status'] ?? $t->status ?? 'active'),
                        'read_only' => (bool) ($club['read_only'] ?? false),
                        'version' => 1,
                        'updated_at' => $t->updated_at?->toIso8601String(),
                    ];
                })->values()->all(),
                'courts' => $courts->map(function (Court $c): array {
                    $courtContract = Contract::court($c);

                    return [
                        'id' => (string) $c->id,
                        'tenant_id' => (string) $c->tenant_id,
                        'name' => $c->name,
                        'indoor_outdoor' => $c->court_type === 'outdoor' ? 'outdoor' : 'indoor',
                        'surface_type' => $c->surface_type,
                        'status' => (string) ($courtContract['status'] ?? ($c->is_active ? 'active' : 'inactive')),
                        'is_active' => (bool) $c->is_active,
                        'hourly_rate' => number_format((float) ($c->hourly_rate ?? 0), 2, '.', ''),
                        'operating_hours' => $c->operatingHours->map(fn ($h): array => [
                            'day_of_week' => (int) $h->day_of_week,
                            'open_time' => $h->open_time,
                            'close_time' => $h->close_time,
                            'is_closed' => (bool) ($h->is_closed ?? false),
                        ])->values()->all(),
                        'price_rules' => $c->priceRules->map(fn ($r): array => [
                            'day_of_week' => $r->day_of_week !== null ? (int) $r->day_of_week : null,
                            'start_time' => (string) ($r->start_time ?? $r->starts_at ?? '00:00'),
                            'end_time' => (string) ($r->end_time ?? $r->ends_at ?? '24:00'),
                            'price' => number_format((float) ($r->price ?? $c->hourly_rate ?? 0), 2, '.', ''),
                        ])->values()->all(),
                        'blocked_schedules' => $c->blockedSchedules->map(fn ($b): array => [
                            'starts_at' => $b->starts_at?->toIso8601String(),
                            'ends_at' => $b->ends_at?->toIso8601String(),
                            'reason' => (string) ($b->reason ?? 'Blocked'),
                        ])->values()->all(),
                        'version' => (int) ($c->getAttributes()['version'] ?? 1),
                        'updated_at' => $c->updated_at?->toIso8601String(),
                    ];
                })->values()->all(),
                'players' => $players->map(fn (User $p): array => [
                    'id' => (string) $p->id,
                    'name' => $p->name,
                    'home_city' => $p->playerProfile?->city ?? null,
                    'phone_last4' => $p->phone ? substr(preg_replace('/\D+/', '', (string) $p->phone) ?? '', -4) ?: null : null,
                    'skill_level' => $p->playerProfile?->skill_level ?? 'all',
                    'updated_at' => $p->updated_at?->toIso8601String(),
                ])->values()->all(),
                'bookings' => $bookings->map(fn (Booking $b): array => [
                    'id' => (string) $b->id,
                    'tenant_id' => (string) $b->tenant_id,
                    'court_id' => (string) $b->court_id,
                    'user_id' => $b->user_id !== null ? (string) $b->user_id : null,
                    'booking_reference' => $b->booking_reference,
                    'starts_at' => $b->starts_at?->toIso8601String(),
                    'ends_at' => $b->ends_at?->toIso8601String(),
                    'total_amount' => (string) $b->total_amount,
                    'status' => $b->status,
                    'source' => $b->source,
                    'payment_method' => $b->payment_method,
                    'notes' => $b->notes,
                    'version' => (int) ($b->getAttributes()['version'] ?? 1),
                    'updated_at' => $b->updated_at?->toIso8601String(),
                ])->values()->all(),
                'matches' => $matches->map(fn (GameMatch $m): array => [
                    'id' => (string) $m->id,
                    'venue_id' => $m->venue_id !== null ? (string) $m->venue_id : null,
                    'court_id' => $m->court_id !== null ? (string) $m->court_id : null,
                    'session_id' => $m->session_id !== null ? (string) $m->session_id : null,
                    'tournament_id' => $m->tournament_id !== null ? (string) $m->tournament_id : null,
                    'match_type' => $m->match_type,
                    'category' => $m->category,
                    'format' => $m->format,
                    'status' => $m->status,
                    'scorer_id' => $m->scorer_id !== null ? (string) $m->scorer_id : null,
                    'score' => $m->score,
                    'winner_side' => $m->winner_side,
                    'first_serving' => (int) $m->first_serving,
                    'version' => (int) ($m->getAttributes()['version'] ?? 1),
                    'updated_at' => $m->updated_at?->toIso8601String(),
                ])->values()->all(),
                'scores' => $scoreEvents->map(fn (MatchEvent $e): array => [
                    'id' => (string) $e->id,
                    'match_id' => (string) $e->match_id,
                    'seq' => (int) $e->seq,
                    'event_uuid' => $e->event_uuid,
                    'type' => $e->type,
                    'winner' => $e->winner,
                    'scorer_id' => $e->scorer_id !== null ? (string) $e->scorer_id : null,
                    'created_at' => $e->created_at?->toIso8601String(),
                ])->values()->all(),
                'open_play' => $openPlaySessions->map(function (OpenPlaySession $s): array {
                    $statusVal = $s->status instanceof \BackedEnum ? $s->status->value : (string) $s->status;
                    $courtIds = $s->courts->pluck('id')->map(fn ($cid): string => (string) $cid)->values()->all();
                    if ($courtIds === [] && $s->court_id !== null) {
                        $courtIds = [(string) $s->court_id];
                    }

                    return [
                        'id' => (string) $s->id,
                        'tenant_id' => $s->tenant_id !== null ? (string) $s->tenant_id : null,
                        'venue_id' => $s->tenant_id !== null ? (string) $s->tenant_id : null,
                        'organizer_type' => (string) ($s->organizer_type ?? 'venue'),
                        'organizer_id' => $s->organizer_id !== null ? (string) $s->organizer_id : ($s->tenant_id !== null ? (string) $s->tenant_id : null),
                        'host_id' => $s->host_id !== null ? (string) $s->host_id : null,
                        'host_name' => $s->host?->name,
                        'title' => $s->title,
                        'description' => (string) ($s->description ?? ''),
                        'session_type' => (string) ($s->session_type ?? 'open_play'),
                        'skill_level' => (string) ($s->skill_level ?? 'all'),
                        'play_mode' => (string) ($s->play_mode ?? 'doubles'),
                        'team_mode' => (string) ($s->team_mode ?? 'ad_hoc'),
                        'starts_at' => $s->starts_at?->toIso8601String(),
                        'ends_at' => $s->ends_at?->toIso8601String(),
                        'registration_deadline' => $s->registration_deadline?->toIso8601String(),
                        'capacity' => (int) $s->max_participants,
                        'max_participants' => (int) $s->max_participants,
                        'fee' => number_format((float) ($s->fee ?? 0), 2, '.', ''),
                        'member_fee' => number_format((float) ($s->member_fee ?? $s->fee ?? 0), 2, '.', ''),
                        'members_only' => (bool) $s->members_only,
                        'court_ids' => $courtIds,
                        'courts' => $s->courts->map(fn ($c): array => ['id' => (string) $c->id, 'name' => (string) $c->name])->values()->all(),
                        'status' => $statusVal,
                        'queue_version' => (int) ($s->queue_version ?? 0),
                        'version' => (int) ($s->getAttributes()['version'] ?? 1),
                        'updated_at' => $s->updated_at?->toIso8601String(),
                    ];
                })->values()->all(),
                'participants' => $participants->map(fn (OpenPlayParticipant $p): array => [
                    'id' => (string) $p->id,
                    'session_id' => (string) $p->open_play_session_id,
                    'user_id' => $p->playerKey(),
                    'player_name' => $p->user?->name ?? 'Player',
                    'status' => $p->status,
                    'check_in_status' => $p->check_in_status,
                    'waitlist_position' => $p->waitlist_position,
                    'queue_state' => $p->queue_state,
                    'queue_position' => $p->queue_position,
                    'games_played' => (int) ($p->games_played ?? 0),
                    'version' => (int) ($p->getAttributes()['version'] ?? 1),
                    'updated_at' => $p->updated_at?->toIso8601String(),
                ])->values()->all(),
                'tournaments' => $tournaments->map(fn (Tournament $t): array => [
                    'id' => (string) $t->id,
                    'tenant_id' => $t->tenant_id !== null ? (string) $t->tenant_id : null,
                    'venue_id' => $t->venue_id !== null ? (string) $t->venue_id : ($t->tenant_id !== null ? (string) $t->tenant_id : null),
                    'organizer_id' => $t->organizer_id !== null ? (string) $t->organizer_id : null,
                    'host_type' => $t->host_type,
                    'host_id' => $t->host_id !== null ? (string) $t->host_id : null,
                    'name' => $t->name,
                    'slug' => $t->slug,
                    'description' => (string) ($t->description ?? ''),
                    'status' => $t->status,
                    'format' => $t->format,
                    'match_type' => (string) ($t->match_type ?? 'singles'),
                    'entry_fee' => number_format((float) ($t->entry_fee ?? 0), 2, '.', ''),
                    'capacity' => (int) ($t->capacity ?? $t->max_teams ?? 16),
                    'entries_count' => $t->participants->count(),
                    'starts_at' => $t->starts_at?->toIso8601String(),
                    'ends_at' => $t->ends_at?->toIso8601String(),
                    'registration_deadline' => $t->registration_deadline?->toIso8601String(),
                    'version' => (int) ($t->getAttributes()['version'] ?? 1),
                    'updated_at' => $t->updated_at?->toIso8601String(),
                ])->values()->all(),
                'brackets' => $tournamentMatches->map(fn (TournamentMatch $tm): array => [
                    'id' => (string) $tm->id,
                    'tournament_id' => (string) $tm->tournament_id,
                    'match_id' => $tm->match_id !== null ? (string) $tm->match_id : null,
                    'court_id' => $tm->court_id !== null ? (string) $tm->court_id : null,
                    'round' => (int) ($tm->round_number ?? 1),
                    'match_number' => (int) ($tm->match_number ?? 1),
                    'participant1_id' => $tm->participant1_id !== null ? (string) $tm->participant1_id : null,
                    'participant2_id' => $tm->participant2_id !== null ? (string) $tm->participant2_id : null,
                    'winner_id' => $tm->winner_id !== null ? (string) $tm->winner_id : null,
                    'score' => $tm->score,
                    'bye' => (bool) ($tm->bye ?? false),
                    'status' => $tm->status,
                    'version' => (int) ($tm->getAttributes()['version'] ?? 1),
                    'updated_at' => $tm->updated_at?->toIso8601String(),
                ])->values()->all(),
                'rankings' => $rankings->map(fn (PlayerStatistic $r): array => [
                    'id' => (string) $r->id,
                    'user_id' => (string) $r->user_id,
                    'player_name' => $r->user?->name ?? 'Player',
                    'current_rating' => (float) $r->current_rating,
                    'singles_rating' => (float) ($r->singles_rating ?? $r->current_rating),
                    'doubles_rating' => (float) ($r->doubles_rating ?? $r->current_rating),
                    'matches_played' => (int) ($r->matches_played ?? 0),
                    'wins' => (int) ($r->matches_won ?? 0),
                    'losses' => (int) ($r->matches_lost ?? 0),
                    'singles_matches' => (int) ($r->singles_matches ?? 0),
                    'doubles_matches' => (int) ($r->doubles_matches ?? 0),
                    'updated_at' => $r->updated_at?->toIso8601String(),
                ])->values()->all(),
                'payments' => $payments->map(fn (Payment $p): array => [
                    'id' => (string) $p->id,
                    'tenant_id' => $p->tenant_id !== null ? (string) $p->tenant_id : null,
                    'booking_id' => $p->booking_id !== null ? (string) $p->booking_id : null,
                    'user_id' => $p->user_id !== null ? (string) $p->user_id : null,
                    'amount' => (string) $p->amount,
                    'status' => $p->status,
                    'transaction_reference' => $p->transaction_reference,
                    'created_at' => $p->created_at?->toIso8601String(),
                ])->values()->all(),
                'subscriptions' => $subscriptions->map(fn (TenantSubscription $sub): array => [
                    'id' => (string) $sub->id,
                    'tenant_id' => (string) $sub->tenant_id,
                    'plan_name' => $sub->plan?->name,
                    'status' => $sub->status,
                    'billing_interval' => $sub->billing_interval,
                    'current_period_end' => $sub->current_period_end?->toIso8601String(),
                    'updated_at' => $sub->updated_at?->toIso8601String(),
                ])->values()->all(),
                'open_play_matches' => $openPlayMatches->map(fn (OpenPlayMatch $m): array => [
                    'id' => (string) $m->id,
                    'session_id' => (string) $m->open_play_session_id,
                    'court_id' => $m->court_id !== null ? (string) $m->court_id : null,
                    'status' => $m->status instanceof \BackedEnum ? $m->status->value : (string) $m->status,
                    'score' => $m->score,
                    'winner_side' => $m->winner_side,
                    'version' => (int) ($m->getAttributes()['version'] ?? 1),
                    'updated_at' => $m->updated_at?->toIso8601String(),
                ])->values()->all(),
                'open_play_teams' => $openPlayTeams->map(fn (OpenPlayTeam $team): array => [
                    'id' => (string) $team->id,
                    'session_id' => (string) $team->open_play_session_id,
                    'name' => $team->name,
                    'version' => (int) ($team->getAttributes()['version'] ?? 1),
                    'updated_at' => $team->updated_at?->toIso8601String(),
                ])->values()->all(),
                'community_clubs' => $communityClubs->map(fn (Club $club): array => [
                    'id' => (string) $club->id,
                    'tenant_id' => $club->tenant_id !== null ? (string) $club->tenant_id : null,
                    'name' => $club->name,
                    'slug' => $club->slug,
                    'created_by' => $club->creator_id !== null ? (string) $club->creator_id : null,
                    'version' => (int) ($club->getAttributes()['version'] ?? 1),
                    'updated_at' => $club->updated_at?->toIso8601String(),
                ])->values()->all(),
                'player_profiles' => $playerProfile !== null ? [[
                    'id' => (string) $playerProfile->user_id,
                    'user_id' => (string) $playerProfile->user_id,
                    'in_game_name' => $playerProfile->getAttributes()['in_game_name'] ?? null,
                    'bio' => $playerProfile->getAttributes()['bio'] ?? null,
                    'skill_level' => $playerProfile->getAttributes()['skill_level'] ?? null,
                    'version' => (int) ($playerProfile->getAttributes()['version'] ?? 1),
                    'updated_at' => $playerProfile->updated_at?->toIso8601String(),
                ]] : [],
            ],
        ];
    }

    /**
     * @param  Collection<int, int>  $tenantIds
     * @return Collection<int, Booking>
     */
    private function loadBookings(User $user, Collection $tenantIds, CarbonInterface $from, CarbonInterface $to): Collection
    {
        return Booking::query()
            ->whereBetween('starts_at', [$from, $to])
            ->where(function ($query) use ($user, $tenantIds): void {
                $query->where('user_id', $user->id)
                    ->orWhere('created_by', $user->id);
                if ($tenantIds->isNotEmpty()) {
                    $query->orWhereIn('tenant_id', $tenantIds);
                }
            })
            ->orderBy('starts_at')
            ->limit(150)
            ->get();
    }

    /**
     * @param  Collection<int, int>  $tenantIds
     * @return Collection<int, GameMatch>
     */
    private function loadMatches(User $user, Collection $tenantIds, int $limit): Collection
    {
        return GameMatch::query()
            ->where(function ($query) use ($user, $tenantIds): void {
                $query->where('scorer_id', $user->id)
                    ->orWhere('created_by', $user->id)
                    ->orWhereHas('players', fn ($p) => $p->where('user_id', $user->id));
                if ($tenantIds->isNotEmpty()) {
                    $query->orWhereIn('venue_id', $tenantIds);
                }
            })
            ->orderByDesc('updated_at')
            ->limit($limit)
            ->get();
    }

    private function touchDevice(User $user, string $deviceId, ?string $platform, ?string $appVersion): void
    {
        $device = SyncDevice::query()->updateOrCreate(
            ['user_id' => $user->id, 'device_id' => $deviceId],
            [
                'platform' => $platform,
                'app_version' => $appVersion,
                'last_seen_at' => now(),
            ],
        );

        if ($device->isRevoked()) {
            throw new AccessDeniedHttpException('This device has been revoked from offline synchronization.');
        }
    }
}
