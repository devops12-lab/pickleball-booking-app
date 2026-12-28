<?php

namespace App\Http\Controllers\Api\V1\Public;

use App\Http\Controllers\Controller;
use App\Http\Resources\TournamentResource;
use App\Http\Traits\ApiResponse;
use App\Models\Tournament;
use App\Models\TournamentCategory;
use App\Models\TournamentParticipant;
use App\Models\User;
use App\Support\Compat\CompetitionView;
use App\Support\EventVisibility;
use App\Support\PublicPlayer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\Response;

class TournamentController extends Controller
{
    use ApiResponse;

    /**
     * List public tournaments.
     */
    public function index(Request $request): JsonResponse
    {
        $tournaments = Tournament::with(['tenant', 'categories'])
            ->where('visibility', 'public')
            ->whereIn('status', ['upcoming', 'registration_open', 'in_progress'])
            ->orderBy('starts_at')
            ->paginate($request->integer('per_page', 15));

        return $this->successResponse(
            data: TournamentResource::collection($tournaments),
            meta: [
                'current_page' => $tournaments->currentPage(),
                'total' => $tournaments->total(),
            ]
        );
    }

    /**
     * Show tournament details.
     */
    public function show(Tournament $tournament): JsonResponse
    {
        abort_unless(EventVisibility::of($tournament) === 'public', Response::HTTP_NOT_FOUND, 'Tournament not found.');

        return $this->successResponse(
            data: new TournamentResource($tournament->load(['tenant', 'categories', 'matches'])),
            message: 'Tournament details retrieved.'
        );
    }

    /**
     * Show final results (1st, 2nd, 3rd) for a completed tournament.
     */
    public function results(Tournament $tournament): JsonResponse
    {
        abort_unless(EventVisibility::of($tournament) === 'public', Response::HTTP_NOT_FOUND, 'Tournament not found.');

        if ($tournament->status !== 'completed') {
            return $this->errorResponse(
                'Results are only available for completed tournaments.',
                code: Response::HTTP_NOT_FOUND
            );
        }

        $tournament->load([
            'champion.user.playerProfile', 'champion.partner.playerProfile',
            'runnerUp.user.playerProfile', 'runnerUp.partner.playerProfile',
            'thirdPlace.user.playerProfile', 'thirdPlace.partner.playerProfile',
        ]);

        $divisions = $tournament->divisions()->where('status', 'completed')->get();
        $winners = $divisions->isEmpty() ? new Collection : TournamentParticipant::query()
            ->with(['user.playerProfile', 'partner.playerProfile'])
            ->whereIn('id', $divisions->flatMap(fn (TournamentCategory $division): array => [
                $division->champion_participant_id, $division->runner_up_participant_id, $division->third_place_participant_id,
            ])->filter())
            ->get()
            ->keyBy('id');

        return $this->successResponse(
            data: [
                'tournament' => [
                    'id' => $tournament->id,
                    'name' => $tournament->name,
                    'format' => $tournament->format,
                    'starts_at' => $tournament->starts_at?->toISOString(),
                    'status' => $tournament->status,
                ],
                'placements' => $this->placements($tournament->champion, $tournament->runnerUp, $tournament->thirdPlace),
                'divisions' => $divisions->map(fn (TournamentCategory $division): array => [
                    'id' => (string) $division->id,
                    'name' => $division->name,
                    'format' => $division->format,
                    'placements' => $this->placements(
                        $winners->get($division->champion_participant_id),
                        $winners->get($division->runner_up_participant_id),
                        $winners->get($division->third_place_participant_id),
                    ),
                ])->values()->all(),
            ],
            message: 'Tournament results retrieved.'
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function placements(?TournamentParticipant $first, ?TournamentParticipant $second, ?TournamentParticipant $third): array
    {
        return collect([[1, $first], [2, $second], [3, $third]])
            ->filter(fn (array $item): bool => $item[1] !== null)
            ->map(fn (array $item): array => [
                'place' => $item[0],
                'participant' => [
                    'id' => (string) $item[1]->id,
                    'name' => CompetitionView::entryName($item[1]),
                    'seed' => $item[1]->seed,
                    'players' => collect([$item[1]->user, $item[1]->partner])
                        ->filter()
                        ->map(fn (User $user): array => PublicPlayer::card($user))
                        ->values()
                        ->all(),
                ],
            ])
            ->values()
            ->all();
    }
}
