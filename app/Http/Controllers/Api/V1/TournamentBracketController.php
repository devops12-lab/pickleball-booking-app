<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Traits\ApiResponse;
use App\Models\Tournament;
use App\Models\TournamentMatch;
use App\Services\Brackets\TournamentBracketService;
use App\Services\OrganizerCourtBookings;
use App\Support\Compat\CompetitionView;
use App\Support\EventVisibility;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

class TournamentBracketController extends Controller
{
    use ApiResponse;

    public function __construct(
        private readonly TournamentBracketService $service,
        private readonly OrganizerCourtBookings $courtBookings,
    ) {}

    public function show(Request $request, Tournament $tournament): JsonResponse
    {
        abort_unless(EventVisibility::canOpen($tournament, $request->user()?->id), 404, 'Tournament not found.');

        $includePrivate = $request->user() !== null && $this->service->canManage($request->user(), $tournament);

        return $this->successResponse(
            $this->service->buildBracketPayload($tournament, $includePrivate, EventVisibility::isInTournament($tournament, $request->user()?->id)),
            'Tournament bracket retrieved.',
        );
    }

    public function generate(Request $request, Tournament $tournament): JsonResponse
    {
        $validated = $request->validate([
            'format' => ['sometimes', 'string', Rule::in(TournamentBracketService::FORMATS)],
            'seeding_mode' => ['sometimes', 'string', Rule::in(['rating', 'manual', 'random'])],
            'pools' => ['sometimes', 'integer', 'min:2', 'max:4'],
            'confirm_regenerate' => ['sometimes', 'boolean'],
            'manual_seeds' => ['sometimes', 'array'],
            'manual_seeds.*' => ['integer', 'min:1'],
        ]);

        if (CompetitionView::canManage($tournament, (int) $request->user()->id) && $this->courtBookings->isMissingCourts($tournament)) {
            return $this->errorResponse($this->courtBookings->missingMessage($tournament), code: Response::HTTP_CONFLICT);
        }

        $payload = $this->service->generate($tournament, $request->user(), $validated);

        return $this->successResponse($payload, 'Tournament bracket generated.');
    }

    public function updateSettings(Request $request, Tournament $tournament): JsonResponse
    {
        $validated = $request->validate([
            'format' => ['sometimes', 'string', Rule::in(TournamentBracketService::FORMATS)],
            'seeding_mode' => ['sometimes', 'string', Rule::in(['rating', 'manual', 'random'])],
            'pools' => ['sometimes', 'integer', 'min:2', 'max:4'],
            'visibility' => ['sometimes', 'string', Rule::in(['public', 'unlisted', 'private'])],
            'manual_seeds' => ['sometimes', 'array'],
            'manual_seeds.*' => ['integer', 'min:1'],
        ]);

        $payload = $this->service->updateSettings($tournament, $request->user(), $validated);

        return $this->successResponse($payload, 'Tournament bracket settings updated.');
    }

    public function submitResult(Request $request, Tournament $tournament, TournamentMatch $match): JsonResponse
    {
        $validated = $request->validate([
            'winner_id' => ['required', 'integer'],
            'score' => ['nullable', 'string', 'max:64'],
            'walkover' => ['sometimes', 'boolean'],
            'is_correction' => ['sometimes', 'boolean'],
            'notes' => ['nullable', 'string', 'max:300'],
        ]);

        $payload = $this->service->submitResult($tournament, $match, $request->user(), $validated);

        return $this->successResponse($payload, 'Match result recorded and bracket updated.');
    }

    public function dispute(Request $request, Tournament $tournament, TournamentMatch $match): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        $payload = $this->service->disputeResult($tournament, $match, $request->user(), (string) $validated['reason']);

        return $this->successResponse($payload, 'Match result marked as disputed.');
    }

    public function publish(Request $request, Tournament $tournament): JsonResponse
    {
        $validated = $request->validate([
            'visibility' => ['sometimes', 'string', Rule::in(['public', 'unlisted'])],
        ]);

        $payload = $this->service->setPublication($tournament, $request->user(), true, $validated['visibility'] ?? 'public');

        return $this->successResponse($payload, 'Tournament bracket published.');
    }

    public function unpublish(Request $request, Tournament $tournament): JsonResponse
    {
        $payload = $this->service->setPublication($tournament, $request->user(), false);

        return $this->successResponse($payload, 'Tournament bracket unpublished.');
    }

    /**
     * Public, login-free, read-only bracket view with strict visibility enforcement.
     */
    public function publicShow(Request $request, string $slug): JsonResponse
    {
        $tournament = Tournament::query()->where('slug', $slug)->first();
        if ($tournament === null) {
            return $this->errorResponse('Tournament bracket not found.', [], 404);
        }

        $visibility = (string) ($tournament->getAttributes()['visibility'] ?? 'public');
        $shareToken = (string) ($tournament->getAttributes()['share_token'] ?? '');

        if ($visibility === 'private') {
            return $this->errorResponse('This tournament bracket is private.', ['code' => ['bracket_private']], 403);
        }

        if ($visibility === 'unlisted') {
            $provided = (string) $request->query('token', '');
            if ($shareToken === '' || ! hash_equals($shareToken, $provided)) {
                return $this->errorResponse('This bracket needs its full link. Ask the organizer to share it again.', ['code' => ['invalid_share_token']], 403);
            }
        }

        return $this->successResponse(
            $this->service->buildBracketPayload($tournament, includePrivate: false),
            'Public tournament bracket retrieved.',
        );
    }
}
