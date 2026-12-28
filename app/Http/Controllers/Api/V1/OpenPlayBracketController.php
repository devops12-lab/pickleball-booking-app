<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Traits\ApiResponse;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlaySession;
use App\Services\Brackets\OpenPlayBracketService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class OpenPlayBracketController extends Controller
{
    use ApiResponse;

    public function __construct(
        private readonly OpenPlayBracketService $service,
    ) {}

    public function index(Request $request, OpenPlaySession $session): JsonResponse
    {
        Gate::authorize('viewPlayers', $session);

        $includePrivate = $request->user() !== null && $this->service->canManage($request->user(), $session);

        return $this->successResponse(
            $this->service->buildPayload($session, $includePrivate),
            'Open Play match board retrieved.',
        );
    }

    public function generate(Request $request, OpenPlaySession $session): JsonResponse
    {
        $validated = $request->validate([
            'match_format' => ['sometimes', 'string', Rule::in(OpenPlayBracketService::FORMATS)],
            'play_mode' => ['sometimes', 'string', Rule::in(['singles', 'doubles'])],
            'court_limit' => ['sometimes', 'integer', 'min:1', 'max:32'],
        ]);

        // This generator pairs the whole session, whatever group a player is in.
        if ($session->groups()->exists()) {
            return $this->errorResponse('This session has skill groups. Run it from Courts and queue.', code: 409);
        }

        $payload = $this->service->generateMatches($session, $request->user(), $validated);

        return $this->successResponse($payload, 'Open Play matches generated.');
    }

    public function submitResult(Request $request, OpenPlaySession $session, OpenPlayMatch $match): JsonResponse
    {
        $validated = $request->validate([
            'winner_side' => ['required', 'integer', Rule::in([0, 1])],
            'score' => ['nullable', 'string', 'max:64'],
            'is_correction' => ['sometimes', 'boolean'],
        ]);

        $payload = $this->service->submitResult($session, $match, $request->user(), $validated);

        return $this->successResponse($payload, 'Open Play match result recorded.');
    }

    public function rotate(Request $request, OpenPlaySession $session, OpenPlayMatch $match): JsonResponse
    {
        $payload = $this->service->rotateAfterMatch($session, $match, $request->user());

        return $this->successResponse($payload, 'Open Play courts rotated.');
    }

    public function publish(Request $request, OpenPlaySession $session): JsonResponse
    {
        $validated = $request->validate([
            'visibility' => ['sometimes', 'string', Rule::in(['public', 'unlisted'])],
        ]);

        $payload = $this->service->setPublication($session, $request->user(), true, $validated['visibility'] ?? 'public');

        return $this->successResponse($payload, 'Open Play scoreboard published.');
    }

    public function unpublish(Request $request, OpenPlaySession $session): JsonResponse
    {
        $payload = $this->service->setPublication($session, $request->user(), false);

        return $this->successResponse($payload, 'Open Play scoreboard unpublished.');
    }

    /**
     * Public, login-free, read-only Open Play scoreboard with strict visibility enforcement.
     */
    public function publicShow(Request $request, string $slug): JsonResponse
    {
        $session = OpenPlaySession::query()->where('slug', $slug)->first();
        if ($session === null) {
            return $this->errorResponse('Open Play match board not found.', [], 404);
        }

        $visibility = (string) ($session->getAttributes()['visibility'] ?? 'private');
        $shareToken = (string) ($session->getAttributes()['share_token'] ?? '');

        if ($visibility === 'private') {
            return $this->errorResponse('This Open Play scoreboard is private.', ['code' => ['scoreboard_private']], 403);
        }

        if ($visibility === 'unlisted') {
            $provided = (string) $request->query('token', '');
            if ($shareToken === '' || ! hash_equals($shareToken, $provided)) {
                return $this->errorResponse('This scoreboard needs its full link. Ask the host to share it again.', ['code' => ['invalid_share_token']], 403);
            }
        }

        return $this->successResponse(
            $this->service->buildPayload($session, includePrivate: false),
            'Public Open Play scoreboard retrieved.',
        );
    }
}
