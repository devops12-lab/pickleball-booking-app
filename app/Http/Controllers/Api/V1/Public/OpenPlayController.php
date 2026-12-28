<?php

namespace App\Http\Controllers\Api\V1\Public;

use App\Enums\SessionStatus;
use App\Http\Controllers\Controller;
use App\Http\Traits\ApiResponse;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Support\Compat\Contract;
use App\Support\EventVisibility;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class OpenPlayController extends Controller
{
    use ApiResponse;

    /**
     * Session fields every public payload is built from. Plain arrays via the
     * shared contract builder, so this listing and the signed-in session
     * endpoints can never drift apart.
     */
    private const PUBLIC_RELATIONS = [
        'court', 'courts', 'host', 'tenant.venueProfile', 'tenant.subscription',
        'organizerClub', 'participants.user.playerProfile', 'feePayments.refunds',
    ];

    /**
     * List public open play sessions. Drafts, pending/rejected and finished
     * sessions never appear; only future sessions do.
     */
    public function index(Request $request): JsonResponse
    {
        $perPage = min(max($request->integer('per_page', 15), 1), 50);

        $sessions = OpenPlaySession::query()
            ->with(self::PUBLIC_RELATIONS)
            ->whereIn('status', ['scheduled', 'in_progress', 'published', 'registration_open', 'check_in_open', 'ready', 'live'])
            ->where('access', 'public')
            ->where('starts_at', '>=', now())
            ->orderBy('starts_at')
            ->paginate($perPage);

        return $this->successResponse(
            data: collect($sessions->items())
                ->map(fn (OpenPlaySession $session): array => Contract::openPlaySession($session, null))
                ->values()
                ->all(),
            meta: [
                'current_page' => $sessions->currentPage(),
                'last_page' => $sessions->lastPage(),
                'per_page' => $perPage,
                'total' => $sessions->total(),
            ],
        );
    }

    /**
     * Show open play session details. The same visibility rule as the
     * signed-in v2 endpoint, minus the member/manager escapes: drafts and
     * pending/rejected sessions stay invisible to visitors.
     */
    public function show(OpenPlaySession $session): JsonResponse
    {
        $legacy = Contract::openPlayStatus($session);

        if (EventVisibility::access($session) !== 'public' || $session->status === SessionStatus::Draft || in_array($legacy, ['pending_approval', 'rejected'], true)) {
            return $this->errorResponse(
                message: 'Open play session not found.',
                code: Response::HTTP_NOT_FOUND,
            );
        }

        $session->load(self::PUBLIC_RELATIONS);

        return $this->successResponse(
            data: Contract::openPlayDetail($session, null),
            message: 'Open play session details retrieved.',
        );
    }

    /**
     * Show final results (top 3 by wins) for a completed open-play session.
     */
    public function results(OpenPlaySession $session): JsonResponse
    {
        if (EventVisibility::access($session) !== 'public' || $session->status !== SessionStatus::Completed) {
            return $this->errorResponse(
                'Results are only available for completed sessions.',
                code: Response::HTTP_NOT_FOUND
            );
        }

        $games = $session->queueGames()
            ->whereNotNull('winner')
            ->whereNotNull('ended_at')
            ->get();

        $wins = [];
        $gamesPlayed = [];

        foreach ($games as $game) {
            $allParticipants = array_merge($game->team_a ?? [], $game->team_b ?? []);

            foreach ($allParticipants as $pid) {
                $gamesPlayed[$pid] = ($gamesPlayed[$pid] ?? 0) + 1;
            }

            $winningTeam = $game->winner === 'a' ? ($game->team_a ?? []) : ($game->team_b ?? []);

            foreach ($winningTeam as $pid) {
                $wins[$pid] = ($wins[$pid] ?? 0) + 1;
            }
        }

        $ranked = collect($gamesPlayed)
            ->map(fn (int $gp, int|string $pid): array => [
                'participant_id' => (int) $pid,
                'wins' => $wins[$pid] ?? 0,
                'games_played' => $gp,
            ])
            ->sort(fn (array $a, array $b): int => ($b['wins'] <=> $a['wins']) ?: ($b['games_played'] <=> $a['games_played']))
            ->values()
            ->take(3);

        $participantIds = $ranked->pluck('participant_id')->all();
        $participants = OpenPlayParticipant::whereIn('id', $participantIds)
            ->with('user')
            ->get()
            ->keyBy('id');

        $placements = $ranked->values()->map(fn (array $row, int $index): array => [
            'place' => $index + 1,
            'participant' => [
                'id' => (string) $row['participant_id'],
                'name' => (string) ($participants[$row['participant_id']]?->user?->name ?? 'Unknown'),
                'players' => $participants[$row['participant_id']]?->user ? [[
                    'id' => (string) $participants[$row['participant_id']]->user->id,
                    'name' => (string) $participants[$row['participant_id']]->user->name,
                ]] : [],
            ],
            'wins' => $row['wins'],
            'games_played' => $row['games_played'],
        ])->all();

        return $this->successResponse(
            data: [
                'session' => [
                    'id' => $session->id,
                    'title' => $session->title,
                    'starts_at' => $session->starts_at?->toISOString(),
                    'status' => $session->status->value,
                ],
                'placements' => $placements,
            ],
            message: 'Open play session results retrieved.'
        );
    }
}
