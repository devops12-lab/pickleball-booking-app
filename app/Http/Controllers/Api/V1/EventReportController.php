<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Traits\ApiResponse;
use App\Models\OpenPlaySession;
use App\Services\Events\CompletionChecks;
use App\Services\Events\EventReports;
use App\Support\Events\EventRef;
use App\Support\EventVisibility;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

/** The final report of a finished event, and what is left before one can end. */
class EventReportController extends Controller
{
    use ApiResponse;

    /** Whoever can open the event can read its report, for as long as it exists. */
    public function show(Request $request, EventReports $reports, string $type, string $event): JsonResponse
    {
        $viewer = $request->user() ?? Auth::guard('sanctum')->user();
        $viewerId = $viewer === null ? null : (int) $viewer->id;
        $token = $request->query('token');
        $token = is_string($token) ? $token : null;
        $found = EventRef::find($type, $event);

        if ($found === null || ! EventRef::canView($found, $viewerId, $token)) {
            return $this->errorResponse("We couldn't find that event.", code: Response::HTTP_NOT_FOUND);
        }

        EventVisibility::rememberLink($found, $viewerId, $token);

        if (! EventReports::isFinished($found)) {
            return $this->errorResponse('The report is ready once the event is finished.', code: Response::HTTP_CONFLICT);
        }

        return $this->successResponse(data: $reports->view($found, $viewerId));
    }

    public function checks(Request $request, CompletionChecks $checks, OpenPlaySession $session): JsonResponse
    {
        Gate::authorize('manage', $session);

        return $this->successResponse(data: $checks->of($session, $request->header('X-Device-Id')));
    }
}
