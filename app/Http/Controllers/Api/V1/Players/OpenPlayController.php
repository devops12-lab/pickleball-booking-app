<?php

namespace App\Http\Controllers\Api\V1\Players;

use App\Http\Controllers\Api\V1\OpenPlaySessionController;
use App\Http\Controllers\Controller;
use App\Http\Traits\ApiResponse;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Support\EventVisibility;
use App\Support\OpenPlay\JoinRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class OpenPlayController extends Controller
{
    use ApiResponse;

    /**
     * List open-play sessions joined by player.
     */
    public function index(Request $request): JsonResponse
    {
        $sessions = OpenPlayParticipant::with(['session.court.facility'])
            ->where('user_id', $request->user()->id)
            ->get();

        return $this->successResponse(
            data: $sessions,
            message: 'Player open play registrations.'
        );
    }

    /**
     * Join an open-play session.
     */
    public function join(Request $request, OpenPlaySession $session): JsonResponse
    {
        $user = $request->user();

        if (! EventVisibility::canOpen($session, (int) $user->id)) {
            return $this->errorResponse('Session not found.', code: Response::HTTP_NOT_FOUND);
        }

        if ((float) $session->fee > 0 || $session->members_only || JoinRules::of($session)->needsApproval()) {
            return $this->errorResponse(
                "This session has a fee or rules for joining. Register on the session's page.",
                code: Response::HTTP_CONFLICT,
            );
        }

        return app(OpenPlaySessionController::class)->register($request, $session);
    }
}
