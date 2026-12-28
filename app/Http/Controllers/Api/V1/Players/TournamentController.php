<?php

namespace App\Http\Controllers\Api\V1\Players;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tournaments\RegisterTournamentRequest;
use App\Http\Traits\ApiResponse;
use App\Models\Tournament;
use App\Models\TournamentParticipant;
use App\Services\OrganizerCourtBookings;
use App\Support\Compat\CompetitionView;
use App\Support\EventVisibility;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class TournamentController extends Controller
{
    use ApiResponse;

    /**
     * List tournaments registered by player.
     */
    public function index(Request $request): JsonResponse
    {
        $registrations = TournamentParticipant::with(['tournament', 'category'])
            ->where('user_id', $request->user()->id)
            ->get();

        return $this->successResponse(
            data: $registrations,
            message: 'Player tournament registrations.'
        );
    }

    /**
     * Register for a tournament.
     */
    public function register(RegisterTournamentRequest $request, Tournament $tournament): JsonResponse
    {
        $user = $request->user();
        $validated = $request->validated();

        if (! EventVisibility::canOpen($tournament, (int) $user->id)) {
            return $this->errorResponse('Tournament not found.', code: Response::HTTP_NOT_FOUND);
        }

        if ($tournament->divisions()->exists()) {
            return $this->errorResponse(
                "This tournament has divisions. Register on the tournament's page, where you can choose yours.",
                code: Response::HTTP_CONFLICT,
            );
        }

        if ((float) $tournament->entry_fee > 0) {
            return $this->errorResponse(
                "This tournament has an entry fee. Register on the tournament's page, where you can choose how to pay.",
                code: Response::HTTP_CONFLICT,
            );
        }

        return DB::transaction(function () use ($tournament, $user, $validated): JsonResponse {
            // Locked, so two players can't take the last place.
            $tournament = Tournament::query()->lockForUpdate()->findOrFail($tournament->id);

            // Closed, full, already drawn, or already in it.
            $block = CompetitionView::registrationBlock($tournament, (int) $user->id);

            if ($block !== null) {
                return $this->errorResponse($block, code: Response::HTTP_CONFLICT);
            }

            if (app(OrganizerCourtBookings::class)->isMissingCourts($tournament)) {
                return $this->errorResponse(
                    "The organizer is still arranging the courts, so this tournament can't take entries right now.",
                    code: Response::HTTP_CONFLICT,
                );
            }

            $participant = TournamentParticipant::firstOrCreate(
                ['tournament_id' => $tournament->id, 'user_id' => $user->id],
                array_merge($validated, [
                    'status' => 'registered',
                ])
            );

            return $this->successResponse(
                data: $participant->load(['tournament', 'category']),
                message: "Successfully registered for tournament: {$tournament->name}.",
                code: Response::HTTP_CREATED
            );
        });
    }
}
