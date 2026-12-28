<?php

namespace App\Http\Controllers\Api\V1\Organizers;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tournaments\StoreTournamentRequest;
use App\Http\Requests\Tournaments\UpdateTournamentRequest;
use App\Http\Resources\TournamentResource;
use App\Http\Traits\ApiResponse;
use App\Models\Court;
use App\Models\Tenant;
use App\Models\Tournament;
use App\Models\TournamentFeePayment;
use App\Services\BookingAvailabilityService;
use App\Services\OrganizerCourtBookings;
use App\Services\TenantContextService;
use App\Support\Compat\CompetitionView;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class TournamentController extends Controller
{
    use ApiResponse;

    public function __construct(
        protected TenantContextService $tenantContext,
        private readonly OrganizerCourtBookings $courtBookings,
        private readonly BookingAvailabilityService $availability,
    ) {}

    /**
     * List tournaments organized by user.
     */
    public function index(Request $request): JsonResponse
    {
        $tournaments = Tournament::with(['tenant', 'categories', 'participants'])
            ->where('organizer_id', $request->user()->id)
            ->latest('starts_at')
            ->paginate($request->integer('per_page', 15));

        return $this->successResponse(
            data: TournamentResource::collection($tournaments),
            message: 'Organized tournaments retrieved.',
            meta: [
                'current_page' => $tournaments->currentPage(),
                'total' => $tournaments->total(),
            ]
        );
    }

    /**
     * Create a new tournament.
     */
    public function store(StoreTournamentRequest $request): JsonResponse
    {
        $user = $request->user();
        $tenantId = $this->tenantContext->getTenantId() ?? $request->input('tenant_id');

        if (! $tenantId) {
            $tenant = Tenant::first();
            $tenantId = $tenant?->id ?? 1;
        }

        $validated = $request->validated();

        $slug = Str::slug($validated['name']);
        if (Tournament::where('tenant_id', $tenantId)->where('slug', $slug)->exists()) {
            $slug .= '-'.Str::lower(Str::random(4));
        }

        $starts = CarbonImmutable::parse($validated['starts_at'])->utc();
        $ends = CarbonImmutable::parse($validated['ends_at'])->utc();
        $isVenueHost = CompetitionView::canManageVenue((int) $tenantId, (int) $user->id);

        $tournament = DB::transaction(function () use ($validated, $tenantId, $user, $slug, $starts, $ends, $isVenueHost): Tournament|string {
            // This route has no court list. An outside organizer plays on the courts
            // they booked for the whole time, or asks the venue for its free ones.
            $free = $isVenueHost
                ? collect()
                : Court::query()->where('tenant_id', $tenantId)->where('is_active', true)->orderBy('id')->lockForUpdate()->get()
                    ->reject(fn (Court $court): bool => $this->availability->hasConflictingEvent($court, $starts, $ends)
                        || $this->availability->hasConflictingBooking($court, $starts, $ends, null, (int) $user->id))
                    ->values();
            $booked = $free->filter(fn (Court $court): bool => $this->courtBookings->refusal((int) $user->id, [$court], $starts, $ends, 'a tournament') === null)->values();
            $courts = $booked->isNotEmpty() ? $booked : $free;

            if (! $isVenueHost && $courts->isEmpty()) {
                return 'No court is free at that venue for the whole tournament. Choose another time.';
            }

            $tournament = Tournament::create(array_merge($validated, [
                'tenant_id' => $tenantId,
                'organizer_id' => $user->id,
                'host_type' => $isVenueHost ? 'venue' : 'personal',
                'host_id' => $isVenueHost ? $tenantId : $user->id,
                'slug' => $slug,
                'status' => 'upcoming',
            ] + ($isVenueHost ? [] : ['court_ids' => $courts->pluck('id')->all()])));

            if (! $isVenueHost) {
                $this->courtBookings->settle($tournament, $courts);
            }

            return $tournament;
        });

        if (is_string($tournament)) {
            return $this->errorResponse($tournament, errors: ['court_ids' => [$tournament]], code: Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->successResponse(
            data: new TournamentResource($tournament),
            message: 'Tournament created.',
            code: Response::HTTP_CREATED
        );
    }

    /**
     * Show tournament details.
     */
    public function show(Request $request, Tournament $tournament): JsonResponse
    {
        if ($tournament->organizer_id !== $request->user()->id && ! $request->user()->isSystemAdmin()) {
            return $this->errorResponse('Unauthorized tournament access.', code: Response::HTTP_FORBIDDEN);
        }

        return $this->successResponse(
            data: new TournamentResource($tournament->load(['tenant', 'categories', 'matches'])),
            message: 'Tournament details retrieved.'
        );
    }

    /**
     * Update tournament details.
     */
    public function update(UpdateTournamentRequest $request, Tournament $tournament): JsonResponse
    {
        if ($tournament->organizer_id !== $request->user()->id && ! $request->user()->isSystemAdmin()) {
            return $this->errorResponse('Unauthorized tournament access.', code: Response::HTTP_FORBIDDEN);
        }

        $tournament->fill($request->validated());
        $isMoved = $tournament->isDirty(['starts_at', 'ends_at']);

        $mustSettle = $isMoved && ! $tournament->isExternal() && OrganizerCourtBookings::isOutsideHost($tournament->host_type);

        if ($mustSettle && in_array($tournament->status, ['in_progress', 'completed', 'cancelled'], true)) {
            return $this->errorResponse("This tournament has started, so its time can't change.", code: Response::HTTP_CONFLICT);
        }

        $taken = DB::transaction(function () use ($tournament, $mustSettle): ?Court {
            $courts = $mustSettle
                ? Court::query()->whereIn('id', array_map('intval', $tournament->court_ids ?? []))->orderBy('id')->lockForUpdate()->get()
                : collect();
            $taken = $courts->first(fn (Court $court): bool => $this->availability->hasConflictingEvent($court, $tournament->starts_at, $tournament->ends_at, null, (int) $tournament->id)
                || $this->availability->hasConflictingBooking($court, $tournament->starts_at, $tournament->ends_at, null, (int) $tournament->organizer_id));

            if ($taken !== null) {
                return $taken;
            }

            $tournament->save();

            if ($mustSettle && $courts->isNotEmpty()) {
                $this->courtBookings->settle($tournament, $courts);
            }

            return null;
        });

        if ($taken !== null) {
            return $this->errorResponse("{$taken->name} is already taken at that time.", errors: ['starts_at' => ["{$taken->name} is already taken at that time."]], code: Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->successResponse(
            data: new TournamentResource($tournament),
            message: 'Tournament updated.'
        );
    }

    /**
     * Delete tournament.
     */
    public function destroy(Request $request, Tournament $tournament): JsonResponse
    {
        if ($tournament->organizer_id !== $request->user()->id && ! $request->user()->isSystemAdmin()) {
            return $this->errorResponse('Unauthorized tournament access.', code: Response::HTTP_FORBIDDEN);
        }

        if (TournamentFeePayment::query()->where('tournament_id', $tournament->id)->exists()) {
            return $this->errorResponse(
                'This tournament has payments on record. Cancel it instead, so the payment history is kept.',
                code: Response::HTTP_CONFLICT,
            );
        }

        $tournament->delete();

        return $this->successResponse(
            message: 'Tournament deleted successfully.'
        );
    }
}
