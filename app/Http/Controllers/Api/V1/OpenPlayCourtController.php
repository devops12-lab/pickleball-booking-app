<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\CourtAllocationStatus;
use App\Events\OpenPlay\CourtStatusChanged;
use App\Http\Controllers\Controller;
use App\Http\Traits\ApiResponse;
use App\Models\Court;
use App\Models\OpenPlaySession;
use App\Services\AuditLogService;
use App\Services\OpenPlay\AutoPlanner;
use App\Services\OpenPlay\CourtAllocator;
use App\Services\OpenPlay\PlayoffBracketEngine;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/** Lets the host pause, close and reopen a session's courts. */
class OpenPlayCourtController extends Controller
{
    use ApiResponse;

    public function __construct(
        private readonly CourtAllocator $courts,
        private readonly AutoPlanner $autoPlanner,
        private readonly PlayoffBracketEngine $playoffs,
        private readonly AuditLogService $auditLog,
    ) {}

    public function updateStatus(Request $request, OpenPlaySession $session, Court $court): JsonResponse
    {
        Gate::authorize('manage', $session);

        $validated = $request->validate([
            'status' => ['required', 'string', Rule::in([CourtAllocationStatus::Available->value, ...CourtAllocationStatus::heldValues()])],
            'reason' => ['nullable', 'string', 'max:160'],
        ], [
            'status.*' => 'Choose whether the court is open, paused, unavailable or closed.',
            'reason.max' => 'Keep the reason under 160 characters.',
        ]);

        if ($session->status->isTerminal()) {
            return $this->errorResponse('This session has already finished, so its courts cannot be changed.', code: Response::HTTP_CONFLICT);
        }

        $this->courts->initializeCourts($session);
        $allocation = $this->courts->findAllocation($session, (int) $court->id);

        if ($allocation === null) {
            return $this->errorResponse("That court isn't part of this session. Refresh and try again.", code: Response::HTTP_NOT_FOUND);
        }

        $status = CourtAllocationStatus::from($validated['status']);
        $reason = filled($validated['reason'] ?? null) ? trim($validated['reason']) : null;
        $before = ['status' => ($allocation->hold_status ?? $allocation->status)->value, 'reason' => $allocation->hold_reason];
        $updated = $this->courts->hold($allocation, $status, $reason);

        $this->auditLog->log(
            'open_play.court.status_changed',
            $updated,
            $session->tenant_id === null ? null : (int) $session->tenant_id,
            $request->user(),
            $before,
            ['court_id' => (int) $court->id, 'status' => $status->value, 'reason' => $reason],
        );

        $session->increment('queue_version');
        CourtStatusChanged::dispatch((int) $session->id, (int) $court->id, $updated->status->value, $updated->current_match_id);

        // A waiting match can move to this court, or to another one now that this is stopped.
        $fresh = $session->fresh();

        if ($fresh->status->acceptsMatchmaking()) {
            $this->playoffs->fillCourts($fresh);
            $this->autoPlanner->plan($fresh);
        }

        $isFinishing = $status->isHeld() && $updated->current_match_id !== null;

        return $this->successResponse(
            data: ['court_id' => (string) $court->id, 'status' => $updated->status->value, 'hold_status' => $updated->hold_status?->value],
            message: match (true) {
                $isFinishing => "{$court->name} stops after the match that is on it now.",
                $status->isHeld() => "{$court->name} gets no more matches until you open it.",
                default => "{$court->name} is open again.",
            },
        );
    }
}
