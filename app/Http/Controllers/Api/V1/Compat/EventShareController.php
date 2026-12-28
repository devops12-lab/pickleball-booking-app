<?php

namespace App\Http\Controllers\Api\V1\Compat;

use App\Http\Controllers\Controller;
use App\Http\Traits\ApiResponse;
use App\Models\OpenPlaySession;
use App\Models\Tournament;
use App\Services\AuditLogService;
use App\Services\OpenPlay\ShareService;
use App\Support\Compat\CompetitionView;
use App\Support\EventVisibility;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Who can watch an event's live page, and the link to share.
 */
class EventShareController extends Controller
{
    use ApiResponse;

    public function __construct(
        private readonly ShareService $shareService,
        private readonly AuditLogService $auditLog,
    ) {}

    public function updateSession(Request $request, OpenPlaySession $session): JsonResponse
    {
        Gate::authorize('manage', $session);
        $this->change($request, $session, 'open_play.session.visibility_changed');

        return $this->successResponse(data: $this->shareService->qrPayload($session));
    }

    public function showTournament(Request $request, Tournament $tournament): JsonResponse
    {
        abort_unless(CompetitionView::canManage($tournament, (int) $request->user()->id), 403, 'Not allowed.');

        return $this->successResponse(data: $this->shareService->tournamentPayload($tournament));
    }

    public function updateTournament(Request $request, Tournament $tournament): JsonResponse
    {
        abort_unless(CompetitionView::canManage($tournament, (int) $request->user()->id), 403, 'Not allowed.');
        $this->change($request, $tournament, 'tournament.visibility_changed');

        return $this->successResponse(data: $this->shareService->tournamentPayload($tournament));
    }

    private function change(Request $request, OpenPlaySession|Tournament $event, string $action): void
    {
        $data = $request->validate(
            ['visibility' => ['required', 'string', Rule::in(EventVisibility::OPTIONS)]],
            ['visibility.*' => 'Choose who can watch.'],
        );
        $before = EventVisibility::of($event);

        EventVisibility::change($event, $data['visibility']);

        $this->auditLog->log(
            $action,
            $event,
            (int) $event->tenant_id,
            $request->user(),
            ['visibility' => $before],
            ['visibility' => $data['visibility']],
        );
    }
}
