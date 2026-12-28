<?php

namespace App\Http\Controllers\Api\V1\Compat;

use App\Http\Controllers\Controller;
use App\Http\Traits\ApiResponse;
use App\Models\Court;
use App\Models\GameMatch;
use App\Models\PlayerProfile;
use App\Models\Tenant;
use App\Models\Tournament;
use App\Models\TournamentCategory;
use App\Models\TournamentFeePayment;
use App\Models\TournamentMatch;
use App\Models\TournamentParticipant;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\BookingAvailabilityService;
use App\Services\EventReceipts;
use App\Services\Events\SessionDiscovery;
use App\Services\Events\TournamentDiscovery;
use App\Services\EventVenueService;
use App\Services\OpenPlay\SessionFees;
use App\Services\OrganizerCourtBookings;
use App\Services\Sync\SyncChangeTracker;
use App\Services\Tournaments\TournamentCourts;
use App\Services\Tournaments\TournamentDivisions;
use App\Services\UmpireAssignmentManager;
use App\Support\Compat\CompetitionView;
use App\Support\Compat\Contract;
use App\Support\Compat\NotificationService;
use App\Support\Compat\TournamentDraw;
use App\Support\EventFeeReference;
use App\Support\EventMoneyAccess;
use App\Support\EventPlace;
use App\Support\Events\EventCard;
use App\Support\Events\EventFilters;
use App\Support\EventVisibility;
use App\Support\Tournaments\DivisionEligibility;
use App\Support\Tournaments\Divisions;
use App\Support\Tournaments\DrawFormats;
use App\Support\Tournaments\GameInput;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class TournamentController extends Controller
{
    use ApiResponse;

    /** The most a list without pages returns. */
    private const int UNPAGED_LIMIT = 500;

    /** How long a tournament keeps its courts when no end time is sent. */
    private const int DEFAULT_HOURS = 8;

    /**
     * The shortest a match of one game to 11, 15 or 21 points realistically takes,
     * in minutes. Only used to refuse a draw that can't possibly fit.
     */
    private const array SHORTEST_GAME = [11 => 8, 15 => 11, 21 => 15];

    public function __construct(
        private readonly BookingAvailabilityService $availability,
        private readonly OrganizerCourtBookings $courtBookings,
        private readonly EventVenueService $eventVenues,
        private readonly AuditLogService $auditLog,
        private readonly TournamentDivisions $divisions,
        private readonly TournamentCourts $courts,
        private readonly TournamentDiscovery $discovery,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $status = trim((string) $request->query('status', ''));

        if ($status !== '' && ! in_array($status, CompetitionView::STATUSES, true)) {
            return $this->errorResponse(
                message: 'The given data was invalid.',
                errors: ['status' => ['Choose a tournament status.']],
                code: Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        $only = $request->validate([
            ...EventFilters::rules(),
            'format' => ['nullable', Rule::in(CompetitionView::FORMATS)],
            'match_type' => ['nullable', 'in:singles,doubles'],
            'level' => ['nullable', Rule::in(SessionDiscovery::LEVELS)],
        ], [
            ...EventFilters::messages(),
            'format.*' => 'Choose a format.',
            'match_type.*' => 'Choose singles or doubles.',
            'level.*' => 'Choose a skill level.',
        ]);
        $viewer = $this->viewer($request);
        $filters = EventFilters::from($request);
        // `hosted=1`: only the tournaments this account runs, for the organizer area.
        $only['hosted'] = filter_var($request->query('hosted', false), FILTER_VALIDATE_BOOLEAN);
        $query = $this->discovery->query($viewer, $filters, [...$only, 'status' => $status])->with([
            'tenant.venueProfile', 'venue.venueProfile', 'externalVenue', 'divisions',
            'participants.user.playerProfile', 'participants.partner.playerProfile',
        ]);

        // Without a page the whole list comes back, as older apps expect it.
        $page = $filters->isPaged ? $query->paginate($filters->perPage, page: $filters->page) : null;
        $tournaments = $page?->getCollection() ?? $query->limit(self::UNPAGED_LIMIT)->get();

        return $this->successResponse(
            data: $tournaments->map(fn (Tournament $tournament): array => EventCard::tournament($tournament, $viewer, $filters))->values()->all(),
            meta: $page === null ? null : [
                ...EventCard::pageMeta($page),
                'counts' => $this->discovery->counts($viewer, $filters, $only),
            ],
        );
    }

    public function hostingOptions(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return $this->successResponse(data: CompetitionView::hostOptions($user));
    }

    public function clubIndex(Request $request, string $club): JsonResponse
    {
        $tenant = ctype_digit($club)
            ? Tenant::query()->find((int) $club)
            : Tenant::query()->where('slug', $club)->first();

        if ($tenant === null) {
            return $this->errorResponse(message: 'Club not found.', code: Response::HTTP_NOT_FOUND);
        }

        /** @var User $user */
        $user = $request->user();
        $member = CompetitionView::canManageVenue((int) $tenant->id, (int) $user->id);

        if (! $member) {
            return $this->errorResponse(message: 'Not allowed.', code: Response::HTTP_FORBIDDEN);
        }

        $search = mb_strtolower(trim((string) $request->query('search', '')));

        $tournaments = Tournament::query()
            ->with(['tenant.venueProfile', 'venue.venueProfile', 'externalVenue', 'participants.user', 'participants.partner', 'divisions'])
            ->where(function ($query) use ($tenant): void {
                $query->where('tenant_id', $tenant->id)
                    ->orWhere('venue_id', $tenant->id)
                    ->orWhere(function ($host) use ($tenant): void {
                        $host->where('host_type', 'venue')->where('host_id', $tenant->id);
                    });
            })
            ->latest('created_at')
            ->latest('id')
            ->get()
            ->filter(fn (Tournament $tournament): bool => $search === ''
                || str_contains(mb_strtolower((string) $tournament->name), $search)
                || str_contains(mb_strtolower(EventPlace::name($tournament)), $search)
                || str_contains(mb_strtolower((string) $tournament->tenant?->name), $search))
            ->values()
            ->map(fn (Tournament $tournament): array => CompetitionView::summary($tournament, (int) $user->id))
            ->all();

        return $this->successResponse(data: $tournaments);
    }

    public function show(Request $request, Tournament $tournament): JsonResponse
    {
        $viewer = $this->viewer($request);
        $token = $request->query('token');
        $token = is_string($token) ? $token : null;

        if (! EventVisibility::canWatchTournament($tournament, $viewer, $token)) {
            return $this->errorResponse(message: 'Tournament not found.', code: Response::HTTP_NOT_FOUND);
        }

        EventVisibility::rememberLink($tournament, $viewer, $token);

        return $this->successResponse(data: CompetitionView::detail($tournament, $viewer));
    }

    public function store(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $host = $request->input('host');
        $host = is_array($host) ? $host : [];
        $hostType = (string) ($host['type'] ?? '');
        $hostId = (string) ($host['id'] ?? '');
        $hostOption = collect(CompetitionView::hostOptions($user))
            ->first(fn (array $option): bool => $option['type'] === $hostType && $option['id'] === $hostId);

        $name = trim((string) $request->input('name', ''));
        $description = trim((string) $request->input('description', ''));
        $visibility = $request->input('visibility');
        $matchType = (string) $request->input('match_type', '');
        $format = (string) $request->input('format', '');
        $game = $request->input('game');
        $game = is_array($game) ? $game : [];
        $pools = DrawFormats::hasPools($format) ? (int) $request->input('pools', 2) : null;
        $capacity = filter_var($request->input('capacity'), FILTER_VALIDATE_INT);
        $rawFee = $request->input('entry_fee', 0);
        $fee = is_numeric($rawFee) ? (float) $rawFee : null;
        $divisions = $this->divisions->read($request->input('divisions', []));
        $errors = $divisions['errors'];
        // Divisions have a format, a field and a fee of their own.
        $hasDivisions = filled($request->input('divisions'));

        if ($hostOption === null) {
            $errors['host'][] = 'Choose a venue or club you run.';
        }

        if (mb_strlen($name) < 3 || mb_strlen($name) > 80) {
            $errors['name'][] = 'Use 3 to 80 characters.';
        }

        if ($visibility !== null && ! in_array($visibility, EventVisibility::OPTIONS, true)) {
            $errors['visibility'][] = 'Choose who can find it.';
        }

        if (! $hasDivisions && ! in_array($matchType, ['singles', 'doubles'], true)) {
            $errors['match_type'][] = 'Choose singles or doubles.';
        }

        if (! $hasDivisions && ! in_array($format, CompetitionView::FORMATS, true)) {
            $errors['format'][] = 'Choose a format.';
        }

        if (($gameProblem = GameInput::problem($game)) !== null) {
            $errors['game'][] = $gameProblem;
        }

        $place = $this->readPlace($request, $hostType, $hostId);
        $errors += $place['errors'];
        $venue = $place['venue'];
        $external = $place['external'];
        $courtRules = $this->courts->read(
            $request->input('court_rules', []),
            array_keys(array_fill(0, $place['count'], true)),
            array_keys($divisions['rows']),
        );
        $errors += $courtRules['errors'];

        $starts = null;
        $closes = null;

        try {
            $starts = CarbonImmutable::parse((string) $request->input('starts_at', ''))->utc();
        } catch (Throwable) {
            $errors['starts_at'][] = 'Choose a start in the future.';
        }

        try {
            $closes = CarbonImmutable::parse((string) $request->input('registration_closes_at', ''))->utc();
        } catch (Throwable) {
            $errors['registration_closes_at'][] = 'Choose when registration closes, in the future.';
        }

        if ($starts !== null && $starts->lessThan(CarbonImmutable::now())) {
            $errors['starts_at'][] = 'Choose a start in the future.';
        }

        if ($closes !== null && $closes->lessThan(CarbonImmutable::now())) {
            $errors['registration_closes_at'][] = 'Choose when registration closes, in the future.';
        } elseif ($closes !== null && $starts !== null && $closes->greaterThan($starts)) {
            $errors['registration_closes_at'][] = 'Close registration before the tournament starts.';
        }

        if (! $hasDivisions && ($capacity === false || $capacity === null || $capacity < 4 || $capacity > 32)) {
            $errors['capacity'][] = 'Choose 4 to 32 entries.';
        }

        if (! $hasDivisions && ($fee === null || $fee < 0 || $fee > 5000)) {
            $errors['entry_fee'][] = 'Enter ₱0 to ₱5,000.';
        }

        if ($hasDivisions) {
            // Checked with the divisions.
        } elseif ($pools !== null && ($pools < 2 || $pools > 4)) {
            $errors['pools'][] = 'Choose 2 to 4 pools.';
        } elseif ($pools !== null && is_int($capacity) && $capacity < $pools * 3) {
            $errors['capacity'][] = "{$pools} pools need at least ".($pools * 3).' entries.';
        }

        $ends = null;

        if ($starts !== null) {
            try {
                $ends = $request->filled('ends_at')
                    ? CarbonImmutable::parse((string) $request->input('ends_at'))->utc()
                    : $starts->addHours(self::DEFAULT_HOURS);
            } catch (Throwable) {
                $errors['ends_at'][] = 'Choose when the tournament ends.';
            }

            if ($ends !== null && $ends->lessThanOrEqualTo($starts)) {
                $errors['ends_at'][] = 'The tournament must end after it starts.';
            }
        }

        if ($errors !== []) {
            return $this->errorResponse(
                message: 'The given data was invalid.',
                errors: $errors,
                code: Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        /** @var CarbonImmutable $ends */
        /** @var CarbonImmutable $starts */
        /** @var CarbonImmutable $closes */
        $slug = Str::slug($name);
        $base = $slug;
        $suffix = 2;

        // The page address is the slug alone, so it must be unique everywhere.
        while (Tournament::query()->where('slug', $slug)->exists()) {
            $slug = $base.'-'.$suffix;
            $suffix++;
        }

        $hasReset = $request->boolean('grand_final_reset', true);
        $draws = $divisions['rows'] !== [] ? $divisions['rows'] : [
            ['format' => $format, 'capacity' => (int) $capacity, 'pools' => $pools, 'game' => null, 'grand_final_reset' => $hasReset],
        ];

        if ($hostType !== 'venue' && ($tooSmall = $this->courtTimeProblem($draws, CompetitionView::game($game), $place['count'], $starts, $ends)) !== null) {
            return $this->errorResponse(
                message: 'The given data was invalid.',
                errors: ['capacity' => [$tooSmall]],
                code: Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        $tournament = DB::transaction(function () use ($place, $external, $starts, $ends, $closes, $user, $venue, $hostType, $hostId, $name, $slug, $description, $matchType, $game, $fee, $capacity, $pools, $hasReset, $divisions, $courtRules, $draws, $visibility): Tournament|Court {
            $taken = $external === null ? $this->takenCourt($place['court_ids'], $starts, $ends, (int) $user->id) : null;

            if ($taken !== null) {
                return $taken;
            }

            $courts = $external === null
                ? Court::query()->whereIn('id', $place['court_ids'])->orderBy('id')->get()
                : $this->eventVenues->saveCourts($external['courts']);

            $tournament = Tournament::query()->create([
                'tenant_id' => $venue?->id,
                'venue_id' => $venue?->id,
                'venue_mode' => $external === null ? 'registered' : 'external',
                'organizer_id' => $user->id,
                'host_type' => $hostType,
                'host_id' => (int) $hostId,
                'name' => $name,
                'slug' => $slug,
                'description' => $description,
                'format' => $draws[0]['format'],
                'match_type' => $divisions['rows'][0]['match_type'] ?? $matchType,
                'grand_final_reset' => $hasReset,
                'court_ids' => $external === null ? $place['court_ids'] : $courts->modelKeys(),
                'game' => CompetitionView::game($game),
                'starts_at' => $starts,
                'ends_at' => $ends,
                'registration_deadline' => $closes,
                'entry_fee' => $fee ?? 0,
                'max_teams' => $capacity ?: 4,
                'capacity' => $capacity ?: 4,
                'pools' => $pools,
                'status' => 'registration',
            ]);

            $saved = $this->divisions->save($tournament, $divisions['rows']);

            if ($courtRules['rules'] !== []) {
                $rules = $this->courts->withIds($courtRules['rules'], $tournament->court_ids, $saved->pluck('id')->all());
                $this->courts->assertCovered($tournament, $rules);
                $tournament->update(['court_rules' => $rules]);
            }

            $this->settleCourts($tournament, $courts, $external);
            EventVisibility::change($tournament, $visibility ?? 'public');

            return $tournament;
        });

        if ($tournament instanceof Court) {
            return $this->courtTakenError($tournament);
        }

        return $this->successResponse(
            data: CompetitionView::detail($tournament, (int) $user->id),
            message: $tournament->court_request_status === 'pending'
                ? 'Sent to the venue. Registration opens once it approves the courts.'
                : 'Tournament created.',
            code: Response::HTTP_CREATED,
        );
    }

    public function update(Request $request, Tournament $tournament): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if (! CompetitionView::canManage($tournament, (int) $user->id)) {
            return $this->errorResponse(
                message: "Only the tournament's organizers can edit it.",
                code: Response::HTTP_FORBIDDEN,
            );
        }

        if (CompetitionView::status($tournament->status) !== 'registration') {
            return $this->errorResponse(
                message: 'This tournament has started, so its details can no longer change. Cancel it instead.',
                code: Response::HTTP_CONFLICT,
            );
        }

        $errors = [];
        $name = trim((string) $request->input('name', $tournament->name));
        $description = trim((string) $request->input('description', $tournament->description ?? ''));
        $visibility = $request->input('visibility');
        $capacity = filter_var(
            $request->input('capacity', CompetitionView::capacity($tournament)),
            FILTER_VALIDATE_INT,
        );
        $rawFee = $request->input('entry_fee', $tournament->entry_fee ?? 0);
        $fee = is_numeric($rawFee) ? (float) $rawFee : null;
        $entries = CompetitionView::activeEntries($tournament)->count();
        $divisions = $request->has('divisions') ? $this->divisions->read($request->input('divisions') ?? []) : null;
        $errors += $divisions['errors'] ?? [];
        // Divisions have a field and a fee of their own.
        $hasDivisions = $divisions === null ? Divisions::has($tournament) : $divisions['rows'] !== [];

        if (mb_strlen($name) < 3 || mb_strlen($name) > 80) {
            $errors['name'][] = 'Use 3 to 80 characters.';
        }

        if ($visibility !== null && ! in_array($visibility, EventVisibility::OPTIONS, true)) {
            $errors['visibility'][] = 'Choose who can find it.';
        }

        if ($hasDivisions) {
            $capacity = CompetitionView::capacity($tournament);
            $fee = (float) $tournament->entry_fee;
        } elseif ($capacity === false || $capacity === null || $capacity < 4 || $capacity > 32) {
            $errors['capacity'][] = 'Choose 4 to 32 entries.';
        } elseif ($capacity < $entries) {
            $errors['capacity'][] = "There are already {$entries} entries, so the field can't be smaller.";
        }

        if ($fee === null || $fee < 0 || $fee > 5000) {
            $errors['entry_fee'][] = 'Enter ₱0 to ₱5,000.';
        }

        $starts = null;
        $closes = null;

        try {
            $starts = CarbonImmutable::parse((string) ($request->input('starts_at') ?: $tournament->starts_at))->utc();
        } catch (Throwable) {
            $errors['starts_at'][] = 'Choose a valid start time.';
        }

        try {
            $closes = CarbonImmutable::parse((string) ($request->input('registration_closes_at') ?: $tournament->registration_deadline))->utc();
        } catch (Throwable) {
            $errors['registration_closes_at'][] = 'Choose a valid registration deadline.';
        }

        if ($closes !== null && $starts !== null && $closes->greaterThan($starts)) {
            $errors['registration_closes_at'][] = 'Close registration before the tournament starts.';
        }

        // The place changes only when the request names one.
        $place = $request->hasAny(['venue_mode', 'venue_id', 'court_ids', 'external_venue', 'external_courts'])
            ? $this->readPlace($request, $tournament->host_type ?: 'venue', (string) $tournament->host_id, $tournament)
            : null;
        $errors += $place['errors'] ?? [];

        if ($errors !== []) {
            return $this->errorResponse(
                message: 'The given data was invalid.',
                errors: $errors,
                code: Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        /** @var CarbonImmutable $starts */
        /** @var CarbonImmutable $closes */
        // Moving the start keeps the planned length.
        $length = $tournament->starts_at !== null && $tournament->ends_at !== null
            ? max(60, (int) $tournament->starts_at->diffInMinutes($tournament->ends_at))
            : self::DEFAULT_HOURS * 60;
        $ends = $starts->addMinutes($length);
        $external = $place['external'] ?? null;
        $isExternal = $place === null ? $tournament->isExternal() : $external !== null;
        $courtIds = array_map('intval', $place['court_ids'] ?? $tournament->court_ids ?? []);
        $isMoved = $tournament->starts_at === null || ! $tournament->starts_at->equalTo($starts)
            || ($place !== null && ($isExternal !== $tournament->isExternal()
                || (! $isExternal && collect($courtIds)->sort()->values()->all() !== collect($tournament->court_ids ?? [])->map(fn ($id): int => (int) $id)->sort()->values()->all())));

        $taken = DB::transaction(function () use ($tournament, $place, $external, $isExternal, $courtIds, $isMoved, $starts, $ends, $name, $description, $closes, $capacity, $fee, $divisions, $visibility): ?Court {
            $taken = $isMoved && ! $isExternal
                ? $this->takenCourt($courtIds, $starts, $ends, (int) $tournament->organizer_id, (int) $tournament->id)
                : null;

            if ($taken !== null) {
                return $taken;
            }

            $courts = $external === null
                ? Court::query()->whereIn('id', $courtIds)->orderBy('id')->get()
                : $this->eventVenues->saveCourts($external['courts'], $tournament);

            $tournament->update([
                ...($place === null ? [] : [
                    'tenant_id' => $place['venue']?->id,
                    'venue_id' => $place['venue']?->id,
                    'venue_mode' => $isExternal ? 'external' : 'registered',
                    'court_ids' => $courts->modelKeys(),
                    // Rules for courts that are no longer used go with them.
                    'court_rules' => collect($tournament->court_rules ?? [])->whereIn('court_id', $courts->modelKeys())->values()->all() ?: null,
                ]),
                'name' => $name,
                'description' => $description,
                'starts_at' => $starts,
                'ends_at' => $ends,
                'registration_deadline' => $closes,
                'capacity' => $capacity,
                'max_teams' => $capacity,
                'entry_fee' => $fee,
            ]);

            if ($visibility !== null && $visibility !== EventVisibility::of($tournament)) {
                EventVisibility::change($tournament, $visibility);
            }

            if ($divisions !== null) {
                Tournament::query()->lockForUpdate()->find($tournament->id);
                $this->divisions->save($tournament, $divisions['rows']);
            }

            // Older tournaments keep their courts as they are until they move.
            if ($external !== null || ($isMoved && ! $isExternal)) {
                $this->settleCourts($tournament, $courts, $external);
            }

            return null;
        });

        if ($taken !== null) {
            return $this->courtTakenError($taken);
        }

        $tournament->load(['tenant.venueProfile', 'venue.venueProfile', 'participants.user', 'participants.partner', 'matches']);

        return $this->successResponse(
            data: CompetitionView::detail($tournament, (int) $user->id),
            message: 'Tournament updated.',
        );
    }

    public function destroy(Request $request, Tournament $tournament): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if (! CompetitionView::canManage($tournament, (int) $user->id)) {
            return $this->errorResponse(
                message: "Only the tournament's organizers can delete it.",
                code: Response::HTTP_FORBIDDEN,
            );
        }

        if (CompetitionView::status($tournament->status) !== 'registration') {
            return $this->errorResponse(
                message: 'Only a tournament that has not started can be deleted. Cancel it instead.',
                code: Response::HTTP_CONFLICT,
            );
        }

        if (TournamentFeePayment::query()->where('tournament_id', $tournament->id)->exists()) {
            return $this->errorResponse(
                message: 'This tournament has payments on record. Cancel it instead, so the payment history is kept.',
                code: Response::HTTP_CONFLICT,
            );
        }

        $tournament->delete();

        return $this->successResponse(message: 'Tournament deleted.');
    }

    public function register(Request $request, Tournament $tournament): JsonResponse
    {
        // The row stays locked, so two players can't take the last place and a
        // second tap can't enter the same player twice.
        return DB::transaction(fn (): JsonResponse => $this->registerEntry(
            $request,
            Tournament::query()->lockForUpdate()->findOrFail($tournament->id),
        ));
    }

    private function registerEntry(Request $request, Tournament $tournament): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $block = CompetitionView::registrationBlock($tournament, (int) $user->id);

        if ($block !== null) {
            return $this->errorResponse(message: $block, code: Response::HTTP_CONFLICT);
        }

        if ($this->courtBookings->isMissingCourts($tournament)) {
            return $this->errorResponse(
                message: "The organizer is still arranging the courts, so this tournament can't take entries right now.",
                code: Response::HTTP_CONFLICT,
            );
        }

        [$division, $problem] = $this->chosenDivision($request, $tournament, $user);

        if ($problem !== null) {
            return $this->errorResponse(
                message: $problem,
                errors: ['division_id' => [$problem]],
                code: Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        $partnerId = null;

        if (CompetitionView::matchType($division?->match_type ?? $tournament->match_type) === 'doubles') {
            $partnerId = $request->input('partner_id');
            $partnerId = $partnerId === null || $partnerId === '' ? null : (int) $partnerId;
            $partner = $partnerId === null ? null : User::query()->find($partnerId);
            $partnerHasProfile = $partnerId !== null
                && PlayerProfile::query()->where('user_id', $partnerId)->exists();
            $partnerAlreadyIn = $partnerId !== null && CompetitionView::activeEntries($tournament)
                ->contains(fn (TournamentParticipant $entry): bool => (int) $entry->user_id === $partnerId
                    || (int) $entry->partner_id === $partnerId);

            if ($partner === null || ! $partnerHasProfile || $partnerId === (int) $user->id) {
                return $this->errorResponse(
                    message: 'The given data was invalid.',
                    errors: ['partner_id' => ['Choose your partner.']],
                    code: Response::HTTP_UNPROCESSABLE_ENTITY,
                );
            }

            if ($partnerAlreadyIn) {
                return $this->errorResponse(
                    message: 'The given data was invalid.',
                    errors: ['partner_id' => ["{$partner->name} is already in this tournament."]],
                    code: Response::HTTP_UNPROCESSABLE_ENTITY,
                );
            }

            $problem = $division === null
                ? null
                : DivisionEligibility::problem($division, $user, $partner->loadMissing('playerProfile'));

            if ($problem !== null) {
                return $this->errorResponse(
                    message: 'The given data was invalid.',
                    errors: ['partner_id' => [$problem]],
                    code: Response::HTTP_UNPROCESSABLE_ENTITY,
                );
            }
        }

        $fee = Divisions::fee($tournament, $division);
        $method = trim((string) $request->input('payment_method', ''));
        $reference = trim((string) $request->input('reference', ''));
        $receipt = (string) $request->input('receipt', '');
        $pending = false;

        if ($fee > 0) {
            $accepted = collect(Contract::hostPaymentChannels(
                $tournament->host_type,
                (int) $tournament->organizer_id,
                $tournament->venue ?? $tournament->tenant,
            ))
                ->pluck('type')
                ->unique()
                ->values()
                ->all();

            if ($method === '') {
                return $this->errorResponse(
                    message: 'The given data was invalid.',
                    errors: ['payment_method' => ['Choose how you will pay the entry fee.']],
                    code: Response::HTTP_UNPROCESSABLE_ENTITY,
                );
            }

            if ($method !== 'cash' && ! in_array($method, $accepted, true)) {
                return $this->errorResponse(
                    message: 'The given data was invalid.',
                    errors: ['payment_method' => ['Choose a payment channel the host accepts.']],
                    code: Response::HTTP_UNPROCESSABLE_ENTITY,
                );
            }

            if ($method !== 'cash' && mb_strlen($reference) < 4) {
                return $this->errorResponse(
                    message: 'The given data was invalid.',
                    errors: ['reference' => ['Enter the reference number from your receipt.']],
                    code: Response::HTTP_UNPROCESSABLE_ENTITY,
                );
            }

            if ($method !== 'cash' && preg_match('#^data:image/(png|jpeg|webp);base64,#', $receipt) !== 1) {
                return $this->errorResponse(
                    message: 'The given data was invalid.',
                    errors: ['receipt' => ['Upload a screenshot of your receipt (PNG, JPG or WebP).']],
                    code: Response::HTTP_UNPROCESSABLE_ENTITY,
                );
            }

            if ($method !== 'cash' && strlen($receipt) > 7_000_000) {
                return $this->errorResponse(
                    message: 'The given data was invalid.',
                    errors: ['receipt' => ['That image is over 5 MB. Use a smaller screenshot.']],
                    code: Response::HTTP_UNPROCESSABLE_ENTITY,
                );
            }

            if ($method !== 'cash' && EventFeeReference::isUsed($tournament, $method, $reference, (int) $user->id)) {
                return $this->errorResponse(
                    message: 'The given data was invalid.',
                    errors: ['reference' => [EventFeeReference::MESSAGE]],
                    code: Response::HTTP_UNPROCESSABLE_ENTITY,
                );
            }

            $pending = $method !== 'cash';
        }

        try {
            $receiptPath = $pending ? app(EventReceipts::class)->store($receipt) : null;
        } catch (RuntimeException $e) {
            return $this->errorResponse(
                message: 'The given data was invalid.',
                errors: ['receipt' => [$e->getMessage()]],
                code: Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        $entry = TournamentParticipant::query()->create([
            'tournament_id' => $tournament->id,
            'tournament_category_id' => $division?->id,
            'user_id' => $user->id,
            'partner_id' => $partnerId,
            'status' => $pending ? 'pending_payment' : 'registered',
            'fee_due' => $fee,
            'payment_method' => $fee > 0 ? $method : null,
            'payment_reference' => $fee > 0 && $method !== 'cash' ? $reference : null,
            'payment_receipt_path' => $receiptPath,
            'payment_status' => $fee <= 0 ? 'none' : ($pending ? 'pending' : 'cash'),
        ]);

        if ($pending) {
            TournamentFeePayment::query()->create([
                'tournament_id' => $tournament->id,
                'tournament_participant_id' => $entry->id,
                'payer_id' => $user->id,
                'amount' => $fee,
                'method' => $method,
                'status' => 'pending',
                'reference_number' => $reference,
                'received_at' => now(),
            ]);

            // The organizer confirms channel payments by hand: put the receipt in
            // their inbox so it doesn't sit unseen until someone opens the entries.
            NotificationService::notify(
                $tournament->organizer_id === null ? null : (int) $tournament->organizer_id,
                'tournaments',
                'tournament_payment_received',
                "Payment sent for {$tournament->name}",
                sprintf(
                    '%s sent ₱%s by %s · ref %s. Check the receipt, then confirm their entry.',
                    (string) $user->name,
                    number_format($fee, 2),
                    SessionFees::methodName($method),
                    $reference,
                ),
                "/tournaments/{$tournament->slug}",
            );
        }

        $tournament->load(['tenant.venueProfile', 'venue.venueProfile', 'participants.user', 'participants.partner', 'matches']);

        return $this->successResponse(
            data: CompetitionView::detail($tournament, (int) $user->id),
            message: $pending
                ? 'Registered. Your entry is held until the organizer confirms your payment.'
                : 'Registered.',
            code: Response::HTTP_CREATED,
        );
    }

    /**
     * The division the player enters, when the tournament has any.
     *
     * @return array{0: TournamentCategory|null, 1: string|null} the division, and why it can't be entered
     */
    private function chosenDivision(Request $request, Tournament $tournament, User $user): array
    {
        $open = Divisions::of($tournament)->where('status', '!=', 'cancelled')->values();

        if ($open->isEmpty()) {
            return [null, null];
        }

        // With a single division there is nothing to choose.
        $id = $request->input('division_id') ?? ($open->count() === 1 ? $open->first()->id : null);
        $division = is_scalar($id) ? $open->firstWhere('id', (int) $id) : null;

        return $division === null
            ? [null, 'Choose a division.']
            : [$division, CompetitionView::divisionBlock(Divisions::scoped($tournament, $division), $division, (int) $user->id)];
    }

    /** The receipt sent with an entry, for the player who sent it and whoever handles the money. */
    public function entryReceipt(Request $request, Tournament $tournament, int $participant): Response
    {
        $viewer = (int) $request->user()->id;
        $entry = TournamentParticipant::query()->where('tournament_id', $tournament->id)->find($participant);
        $isAllowed = $entry !== null && ((int) $entry->user_id === $viewer || EventMoneyAccess::canRecord($tournament, $viewer));

        return ($isAllowed ? app(EventReceipts::class)->respond($entry->payment_receipt_path, $entry->payment_receipt_url) : null)
            ?? $this->errorResponse(message: "This receipt isn't available.", code: Response::HTTP_NOT_FOUND);
    }

    /** Confirm or turn down the channel payment on an entry. */
    public function decideEntryPayment(
        Request $request,
        Tournament $tournament,
        int $participant,
        string $decision,
    ): JsonResponse {
        /** @var User $user */
        $user = $request->user();

        if (! EventMoneyAccess::canRecord($tournament, (int) $user->id)) {
            return $this->errorResponse(
                message: "Only the tournament's organizers can confirm payments.",
                code: Response::HTTP_FORBIDDEN,
            );
        }

        if (! in_array($decision, ['confirm', 'reject'], true)) {
            return $this->errorResponse(message: 'Choose confirm or reject.', code: Response::HTTP_NOT_FOUND);
        }

        return DB::transaction(fn (): JsonResponse => $this->decideEntry($tournament, $participant, $decision, (int) $user->id));
    }

    private function decideEntry(Tournament $tournament, int $participant, string $decision, int $viewerId): JsonResponse
    {
        $entry = TournamentParticipant::query()
            ->where('tournament_id', $tournament->id)
            ->lockForUpdate()
            ->find($participant);

        if ($entry === null) {
            return $this->errorResponse(message: 'Entry not found.', code: Response::HTTP_NOT_FOUND);
        }

        // A player can withdraw after sending the money. It still has to be
        // answered, so it can be given back.
        if ($entry->payment_status !== 'pending' || ! in_array($entry->status, ['pending_payment', 'withdrawn'], true)) {
            return $this->errorResponse(
                message: 'No channel payment is waiting for a decision.',
                code: Response::HTTP_CONFLICT,
            );
        }

        $isWithdrawn = $entry->status === 'withdrawn';
        $entry->update([
            'status' => $decision === 'confirm' && ! $isWithdrawn ? 'registered' : 'withdrawn',
            'payment_status' => $decision === 'confirm' ? 'paid' : 'rejected',
        ]);

        $payment = TournamentFeePayment::query()
            ->where('tournament_participant_id', $entry->id)
            ->where('status', 'pending')
            ->latest('id')
            ->first();
        $payment?->update([
            'status' => $decision === 'confirm' ? 'confirmed' : 'rejected',
            'received_by' => $decision === 'confirm' ? $viewerId : null,
            'received_at' => now(),
        ]);
        $this->auditLog->log(
            $decision === 'confirm' ? 'tournament.fee.confirmed' : 'tournament.fee.rejected',
            $payment ?? $entry,
            (int) $tournament->tenant_id,
            User::query()->find($viewerId),
            ['status' => 'pending'],
            $payment?->only(['status', 'amount', 'method', 'reference_number']),
        );

        $tournament->load(['tenant.venueProfile', 'venue.venueProfile', 'participants.user', 'participants.partner', 'matches']);

        return $this->successResponse(
            data: CompetitionView::detail($tournament, $viewerId),
            message: $decision === 'confirm'
                ? ($isWithdrawn ? 'Payment confirmed. The player withdrew, so refund it if you agreed to.' : 'Payment confirmed. The entry is in the draw.')
                : 'Payment turned down. The entry was withdrawn.',
        );
    }

    public function withdraw(Request $request, Tournament $tournament): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $entry = CompetitionView::myEntry($tournament, (int) $user->id);

        if ($entry === null) {
            return $this->errorResponse(message: "You're not registered.", code: Response::HTTP_CONFLICT);
        }

        if (CompetitionView::status($tournament->status) !== 'registration') {
            return $this->errorResponse(
                message: "The draw is made. Ask the organizer if you can't play.",
                code: Response::HTTP_CONFLICT,
            );
        }

        $entry->update(['status' => 'withdrawn']);
        $tournament->load(['tenant.venueProfile', 'venue.venueProfile', 'participants.user', 'participants.partner', 'matches']);

        return $this->successResponse(
            data: CompetitionView::detail($tournament, (int) $user->id),
            message: 'Withdrawn.',
        );
    }

    public function start(Request $request, Tournament $tournament): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if (! CompetitionView::canManage($tournament, (int) $user->id)) {
            return $this->errorResponse(
                message: "Only the tournament's organizers can start it.",
                code: Response::HTTP_FORBIDDEN,
            );
        }

        if (CompetitionView::status($tournament->status) !== 'registration') {
            return $this->errorResponse(
                message: 'This tournament has already started.',
                code: Response::HTTP_CONFLICT,
            );
        }

        if ($this->courtBookings->isMissingCourts($tournament)) {
            return $this->errorResponse($this->courtBookings->missingMessage($tournament), code: Response::HTTP_CONFLICT);
        }

        // Entries whose fee is still unconfirmed don't go into the draw.
        $draws = $this->divisions->draws($tournament);

        foreach ($draws as $draw) {
            $need = DrawFormats::fewestEntries($draw['format'], $draw['pools']);
            $count = $draw['entries']->count();

            if ($count < $need) {
                return $this->errorResponse(
                    message: $draw['division'] === null
                        ? "It needs at least {$need} entries to start; it has {$count}."
                        : "{$draw['division']->name} needs at least {$need} entries to start; it has {$count}. Move them to another division, or cancel this one.",
                    code: Response::HTTP_CONFLICT,
                );
            }
        }

        if (($gap = $this->courts->gap($tournament, byEntries: true)) !== null) {
            return $this->errorResponse(message: $gap, code: Response::HTTP_CONFLICT);
        }

        $entries = collect($draws)->flatMap(fn (array $draw): Collection => $draw['entries'])->values();

        $duplicates = $entries
            ->flatMap(fn (TournamentParticipant $entry): array => array_filter([$entry->user_id, $entry->partner_id]))
            ->countBy()
            ->filter(fn (int $count): bool => $count > 1);

        if ($duplicates->isNotEmpty()) {
            $names = User::query()
                ->whereIn('id', $duplicates->keys()->all())
                ->pluck('name')
                ->all();

            return $this->errorResponse(
                message: 'Each player can only be on one team. Remove the duplicate entry for '.implode(', ', $names).' before starting.',
                code: Response::HTTP_CONFLICT,
            );
        }

        SyncChangeTracker::withoutAutoTracking(function () use ($draws, $tournament): void {
            DB::transaction(function () use ($draws, $tournament): void {
                GameMatch::query()->where('tournament_id', $tournament->id)->delete();
                TournamentMatch::query()->where('tournament_id', $tournament->id)->delete();

                foreach ($draws as $position => $draw) {
                    $matchType = CompetitionView::matchType($draw['division']?->match_type ?? $tournament->match_type);

                    foreach ($draw['entries'] as $index => $entry) {
                        $entry->update([
                            'seed' => $index + 1,
                            'rating' => CompetitionView::entryRating($entry, $matchType),
                        ]);
                    }

                    TournamentDraw::build($tournament, $draw['entries'], $draw['division'], $position === 0);
                    $draw['division']?->update(['status' => 'in_progress']);
                }

                $tournament->update([
                    'status' => 'in_progress',
                    'version' => ((int) ($tournament->getAttributes()['version'] ?? 1)) + 1,
                ]);
            }, 5);
        });

        app(SyncChangeTracker::class)->recordUpsert(
            entityType: 'tournament',
            entityId: $tournament->id,
            tenantId: $tournament->tenant_id ? (int) $tournament->tenant_id : null,
            userId: (int) $user->id,
            version: (int) ($tournament->getAttributes()['version'] ?? 1),
            snapshot: [
                'id' => (string) $tournament->id,
                'status' => 'in_progress',
                'version' => (int) ($tournament->getAttributes()['version'] ?? 1),
            ],
        );

        app(UmpireAssignmentManager::class)->announceTournamentMatches($tournament);

        foreach ($draws as $draw) {
            $total = $draw['entries']->count();
            $field = $total.($draw['division'] === null ? '' : " in {$draw['division']->name}");

            foreach ($draw['entries'] as $entry) {
                foreach (array_filter([$entry->user_id, $entry->partner_id]) as $playerId) {
                    NotificationService::send(
                        (int) $playerId,
                        'tournaments',
                        'tournament_draw',
                        "{$tournament->name}: the draw is made",
                        "You're seed {$entry->seed} of {$field}. Your first match is on the tournament page.",
                        "/tournaments/{$tournament->slug}",
                    );
                }
            }
        }

        $tournament->load(['tenant.venueProfile', 'venue.venueProfile', 'participants.user', 'participants.partner', 'matches']);

        return $this->successResponse(
            data: CompetitionView::detail($tournament, (int) $user->id),
            message: 'The draw is made.',
        );
    }

    public function cancel(Request $request, Tournament $tournament): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if (! CompetitionView::canManage($tournament, (int) $user->id)) {
            return $this->errorResponse(
                message: "Only the tournament's organizers can cancel it.",
                code: Response::HTTP_FORBIDDEN,
            );
        }

        if (in_array(CompetitionView::status($tournament->status), ['completed', 'cancelled'], true)) {
            return $this->errorResponse(
                message: 'This tournament is already over.',
                code: Response::HTTP_CONFLICT,
            );
        }

        $reason = trim((string) $request->input('reason', ''));

        if (mb_strlen($reason) < 10) {
            return $this->errorResponse(
                message: 'The given data was invalid.',
                errors: ['reason' => ['Say why in a sentence (at least 10 characters).']],
                code: Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        $tournament->update(['status' => 'cancelled', 'cancel_reason' => $reason]);
        TournamentMatch::query()
            ->where('tournament_id', $tournament->id)
            ->whereIn('status', ['scheduled', 'in_progress', 'bye'])
            ->update(['status' => 'voided']);
        GameMatch::query()
            ->where('tournament_id', $tournament->id)
            ->whereIn('status', ['scheduled', 'in_progress', 'awaiting_confirmation', 'disputed'])
            ->update(['status' => 'voided', 'void_reason' => $reason, 'ended_at' => now()]);
        $tournament->load(['tenant.venueProfile', 'venue.venueProfile', 'participants.user', 'participants.partner', 'matches']);

        return $this->successResponse(
            data: CompetitionView::detail($tournament, (int) $user->id),
            message: 'Tournament cancelled.',
        );
    }

    /**
     * The first court something else is using. The rows stay locked until the
     * surrounding transaction ends. The organizer's own bookings don't count.
     *
     * @param  array<int, int|string>  $courtIds
     */
    private function takenCourt(
        array $courtIds,
        CarbonImmutable $starts,
        CarbonImmutable $ends,
        int $organizerId,
        ?int $tournamentId = null,
    ): ?Court {
        return Court::query()
            ->whereIn('id', array_map('intval', $courtIds))
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->first(fn (Court $court): bool => $this->availability->isBlocked($court, $starts, $ends)
                || $this->availability->hasConflictingEvent($court, $starts, $ends, null, $tournamentId)
                || $this->availability->hasConflictingBooking($court, $starts, $ends, null, $organizerId));
    }

    /** The venue answers a tournament that asked for its courts. */
    public function decideCourts(Request $request, Tournament $tournament, string $decision): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if (! CompetitionView::canDecideCourts($tournament, (int) $user->id)) {
            return $this->errorResponse(
                message: "Only the venue's owner or managers can answer a request for its courts.",
                code: Response::HTTP_FORBIDDEN,
            );
        }

        if ($tournament->court_request_status !== 'pending') {
            return $this->errorResponse(
                message: "This tournament isn't waiting for your approval.",
                code: Response::HTTP_CONFLICT,
            );
        }

        if ($decision === 'decline') {
            $reason = trim((string) $request->input('reason', ''));

            if ($reason === '' || mb_strlen($reason) > 500) {
                return $this->errorResponse(
                    message: 'The given data was invalid.',
                    errors: ['reason' => ['Tell the organizer why, in up to 500 characters.']],
                    code: Response::HTTP_UNPROCESSABLE_ENTITY,
                );
            }

            $this->courtBookings->decline($tournament, $reason);
        } elseif (($taken = $this->courtBookings->approve($tournament)) !== null) {
            return $this->errorResponse(
                message: "{$taken->name} was taken for that time since the request came in. Ask the organizer to choose another time.",
                code: Response::HTTP_CONFLICT,
            );
        }

        $this->auditLog->log(
            "tournament.courts.{$tournament->court_request_status}",
            $tournament,
            (int) $tournament->tenant_id,
            $user,
            null,
            ['reason' => $tournament->court_request_reason],
        );

        return $this->successResponse(
            data: CompetitionView::detail($tournament->fresh(), (int) $user->id),
            message: $decision === 'approve' ? 'Courts approved.' : 'Request turned down.',
        );
    }

    /**
     * Where the tournament is played: a CourtFlex venue and its courts, or an
     * outside place with courts the organizer names.
     *
     * @return array{errors: array<string, list<string>>, venue: Tenant|null, court_ids: list<int>, external: array<string, mixed>|null, count: int}
     */
    private function readPlace(Request $request, string $hostType, string $hostId, ?Tournament $tournament = null): array
    {
        $result = ['errors' => [], 'venue' => null, 'court_ids' => [], 'external' => null, 'count' => 0];
        $mode = (string) $request->input(
            'venue_mode',
            $request->filled('venue_id') ? 'registered' : ($tournament?->venue_mode ?? 'registered'),
        );

        if ($mode === 'external') {
            if ($hostType === 'venue') {
                return [...$result, 'errors' => ['venue_mode' => ['A venue hosts at its own courts.']]];
            }

            $external = $this->eventVenues->read($request);

            return isset($external['errors'])
                ? [...$result, 'errors' => $external['errors']]
                : [...$result, 'external' => $external, 'count' => count($external['courts'])];
        }

        $courtIds = $request->input('court_ids', $tournament?->court_ids ?? []);
        $courtIds = is_array($courtIds) ? array_values(array_unique(array_map('intval', $courtIds))) : [];
        $venue = Tenant::query()->find((int) $request->input('venue_id', $tournament?->venue_id ?? 0));

        if ($venue === null) {
            return [...$result, 'errors' => ['venue_id' => ['Choose the venue.']]];
        }

        $club = Contract::club($venue);
        $errors = [];

        if ($club['status'] !== 'active' || $club['read_only']) {
            $errors['venue_id'][] = 'Choose an active venue.';
        } elseif ($hostType === 'venue' && (string) $venue->id !== $hostId) {
            $errors['venue_id'][] = 'A venue hosts at its own courts.';
        }

        if ($courtIds === [] || Court::query()->where('tenant_id', $venue->id)->whereIn('id', $courtIds)->count() !== count($courtIds)) {
            $errors['court_ids'][] = "Choose at least one of the venue's courts.";
        }

        return [...$result, 'errors' => $errors, 'venue' => $venue, 'court_ids' => $courtIds, 'count' => count($courtIds)];
    }

    /**
     * @param  Collection<int, Court>  $courts
     * @param  array<string, mixed>|null  $external
     */
    private function settleCourts(Tournament $tournament, Collection $courts, ?array $external): void
    {
        if ($external !== null) {
            $this->eventVenues->attach($tournament, $courts, $external['venue']);
            $this->courtBookings->unlink($tournament);
            $this->courtBookings->clearRequest($tournament);

            return;
        }

        $this->eventVenues->detach($tournament);

        if (OrganizerCourtBookings::isOutsideHost($tournament->host_type)) {
            $this->courtBookings->settle($tournament, $courts);
        }
    }

    /**
     * Why the booked court time can't hold a full draw even with the shortest
     * matches and no breaks, or null when it can.
     *
     * @param  list<array<string, mixed>>  $draws  one for each division
     * @param  array<string, mixed>  $game  for draws without rules of their own
     */
    private function courtTimeProblem(array $draws, array $game, int $courts, CarbonImmutable $starts, CarbonImmutable $ends): ?string
    {
        $matches = 0;
        $needed = 0;

        foreach ($draws as $draw) {
            $rules = $draw['game'] ?? $game;
            // The reset match may not be needed, so the shortest draw leaves it out.
            $count = DrawFormats::matches($draw['format'], (int) $draw['capacity'], $draw['pools'], false);
            $matches += $count;
            $needed += $count * ((int) $rules['best_of'] === 3 ? 2 : 1) * (self::SHORTEST_GAME[(int) $rules['target']] ?? 8);
        }

        $entries = array_sum(array_column($draws, 'capacity'));
        $available = $courts * (int) round($starts->diffInMinutes($ends));

        if ($needed <= $available) {
            return null;
        }

        return "A full draw of {$entries} needs {$matches} matches, about ".(int) ceil($needed / 60)
            .' court hours. These courts and hours give '.round($available / 60, 1).'. Add court time or take fewer entries.';
    }

    private function courtTakenError(Court $court): JsonResponse
    {
        return $this->errorResponse(
            message: 'The given data was invalid.',
            errors: ['court_ids' => ["{$court->name} is already taken during the tournament. Choose another court or time."]],
            code: Response::HTTP_UNPROCESSABLE_ENTITY,
        );
    }

    private function viewer(Request $request): ?int
    {
        $user = $request->user() ?? Auth::guard('web')->user();

        return $user === null ? null : (int) $user->id;
    }
}
