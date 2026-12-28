<?php

namespace App\Http\Controllers\Api\V1\Compat;

use App\Http\Controllers\Controller;
use App\Http\Traits\ApiResponse;
use App\Models\Tournament;
use App\Models\User;
use App\Services\Tournaments\TournamentCourts;
use App\Services\Tournaments\TournamentDivisions;
use App\Support\Compat\CompetitionView;
use App\Support\Tournaments\Divisions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/** What an organizer changes about divisions, entries and courts after a tournament is created. */
class TournamentDivisionController extends Controller
{
    use ApiResponse;

    public function __construct(
        private readonly TournamentDivisions $divisions,
        private readonly TournamentCourts $courts,
    ) {}

    public function cancel(Request $request, Tournament $tournament, int $division): JsonResponse
    {
        $user = $this->organizer($request, $tournament);
        $data = $request->validate(
            ['reason' => ['required', 'string', 'min:10', 'max:500']],
            ['reason.*' => 'Say why in a sentence (10 to 500 characters).'],
        );
        $target = Divisions::find($tournament, $division);
        abort_if($target === null, Response::HTTP_NOT_FOUND, 'Division not found.');

        $this->divisions->cancel($tournament, $target, trim($data['reason']), $user);

        return $this->answer($tournament, $user, "{$target->name} was cancelled.");
    }

    public function moveEntry(Request $request, Tournament $tournament, int $participant): JsonResponse
    {
        $user = $this->organizer($request, $tournament);
        $data = $request->validate([
            'division_id' => ['required', 'integer'],
            'allow_ineligible' => ['sometimes', 'boolean'],
        ]);

        $this->divisions->moveEntry($tournament, $participant, (int) $data['division_id'], (bool) ($data['allow_ineligible'] ?? false), $user);

        return $this->answer($tournament, $user, 'Entry moved.');
    }

    public function saveCourtRules(Request $request, Tournament $tournament): JsonResponse
    {
        $user = $this->organizer($request, $tournament);
        $read = $this->courts->read(
            $request->input('court_rules', []),
            array_map(fn (array $court): int => (int) $court['id'], CompetitionView::courts($tournament)),
            Divisions::of($tournament)->modelKeys(),
        );

        if ($read['errors'] !== []) {
            throw ValidationException::withMessages($read['errors']);
        }

        $moved = $this->courts->save($tournament, $read['rules'], $user);

        return $this->answer($tournament, $user, $moved === 0
            ? 'Court rules saved.'
            : "Court rules saved. {$moved} waiting ".($moved === 1 ? 'match' : 'matches').' moved.');
    }

    public function moveMatch(Request $request, Tournament $tournament, int $match): JsonResponse
    {
        $user = $this->organizer($request, $tournament);
        $data = $request->validate([
            'court_id' => ['required', 'integer'],
            'ignore_rules' => ['sometimes', 'boolean'],
        ]);

        $this->courts->moveMatch($tournament, $match, (int) $data['court_id'], (bool) ($data['ignore_rules'] ?? false), $user);

        return $this->answer($tournament, $user, 'Match moved.');
    }

    private function organizer(Request $request, Tournament $tournament): User
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless(
            CompetitionView::canManage($tournament, (int) $user->id),
            Response::HTTP_FORBIDDEN,
            "Only the tournament's organizers can change this.",
        );

        return $user;
    }

    private function answer(Tournament $tournament, User $user, string $message): JsonResponse
    {
        return $this->successResponse(
            data: CompetitionView::detail($tournament->fresh(), (int) $user->id),
            message: $message,
        );
    }
}
