<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Traits\ApiResponse;
use App\Models\Court;
use App\Models\OpenPlaySession;
use App\Models\Tournament;
use App\Services\UmpireAssignmentManager;
use App\Support\Compat\CompetitionView;
use App\Support\OpenPlay\ResultConflictException;
use App\Support\UmpireBoardView;
use App\Support\UmpireDirectory;
use App\Support\UmpireOverlapException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

/**
 * An umpire's own courts, and the umpires of an event for its host.
 */
class UmpireAssignmentController extends Controller
{
    use ApiResponse;

    public function __construct(
        private readonly UmpireAssignmentManager $umpires,
        private readonly UmpireBoardView $board,
    ) {}

    public function index(Request $request): JsonResponse
    {
        return $this->successResponse(data: $this->board->forUmpire((int) $request->user()->id));
    }

    public function sessionHistory(OpenPlaySession $session): JsonResponse
    {
        Gate::authorize('manage', $session);

        return $this->successResponse(data: $this->board->history($session));
    }

    public function tournamentIndex(Request $request, Tournament $tournament): JsonResponse
    {
        $this->authorizeTournament($request, $tournament);

        return $this->successResponse(data: $this->tournamentPayload($tournament));
    }

    public function tournamentCandidates(Request $request, Tournament $tournament): JsonResponse
    {
        $this->authorizeTournament($request, $tournament);

        return $this->successResponse(
            data: UmpireDirectory::search((string) $request->query('search', ''))
                ->map(UmpireDirectory::payload(...))
                ->all(),
        );
    }

    public function assignTournamentCourt(Request $request, Tournament $tournament, Court $court): JsonResponse
    {
        $this->authorizeTournament($request, $tournament);

        $validated = $request->validate([
            'umpire_id' => ['present', 'nullable', 'integer'],
            'allow_overlap' => ['sometimes', 'boolean'],
        ]);

        if (! $this->tournamentCourts($tournament)->contains('id', $court->id)) {
            return $this->errorResponse("This court isn't part of the tournament.", code: Response::HTTP_NOT_FOUND);
        }

        $umpire = $validated['umpire_id'] === null ? null : UmpireDirectory::find((int) $validated['umpire_id']);

        if ($validated['umpire_id'] !== null && $umpire === null) {
            return $this->errorResponse(
                'Choose someone with an active CourtFlex account.',
                errors: ['umpire_id' => ['Choose someone with an active CourtFlex account.']],
                code: Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        try {
            $this->umpires->assign(
                $tournament,
                $court,
                $umpire,
                (int) $request->user()->id,
                $request->boolean('allow_overlap'),
            );
        } catch (UmpireOverlapException $e) {
            return $this->errorResponse($e->getMessage(), errors: ['allow_overlap' => [$e->getMessage()]], code: Response::HTTP_CONFLICT);
        } catch (ResultConflictException $e) {
            return $this->exceptionResponse($e, Response::HTTP_CONFLICT);
        }

        return $this->successResponse(
            data: $this->tournamentPayload($tournament),
            message: $umpire === null ? 'Umpire removed.' : "{$umpire->name} is the umpire for {$court->name}.",
        );
    }

    private function authorizeTournament(Request $request, Tournament $tournament): void
    {
        abort_unless(
            CompetitionView::canManage($tournament, (int) $request->user()->id),
            Response::HTTP_FORBIDDEN,
            "Only the tournament's organizers can manage its umpires.",
        );
    }

    /**
     * @return array{courts: list<array<string, mixed>>, history: list<array<string, mixed>>}
     */
    private function tournamentPayload(Tournament $tournament): array
    {
        $history = $this->board->history($tournament);
        $active = collect($history)->where('status', 'active')->keyBy('court_id');

        return [
            'courts' => $this->tournamentCourts($tournament)
                ->map(fn (Court $court): array => [
                    'court_id' => (string) $court->id,
                    'court_name' => (string) $court->name,
                    'umpire' => $active->get((string) $court->id)['umpire'] ?? null,
                ])
                ->values()
                ->all(),
            'history' => $history,
        ];
    }

    /**
     * The chosen courts, or all of the venue's courts when none were chosen,
     * as the draw does.
     *
     * @return Collection<int, Court>
     */
    private function tournamentCourts(Tournament $tournament): Collection
    {
        $ids = is_array($tournament->court_ids) ? $tournament->court_ids : [];

        return Court::query()
            ->when(
                $ids !== [],
                fn ($query) => $query->whereIn('id', $ids),
                fn ($query) => $query->where('tenant_id', $tournament->venue_id ?? $tournament->tenant_id),
            )
            ->orderBy('id')
            ->get();
    }
}
