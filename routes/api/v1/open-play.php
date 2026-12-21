<?php

use App\Http\Controllers\Api\V1\OpenPlaySessionController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Open Play v2 REST Routes (/api/v1/*)
|--------------------------------------------------------------------------
|
| These routes serve the revamped Open Play module with the new service layer.
| The existing compat routes remain unchanged for backward compatibility.
|
*/

// Public, login-free endpoints
Route::middleware(['throttle:public-api'])->group(function (): void {
    Route::get('/public/open-play/{slug}/live', [OpenPlaySessionController::class, 'publicLive'])
        ->name('open_play.public.live');

    // Session browsing (auth is optional; joined/hosted scopes need a signed-in viewer)
    Route::get('/open-play', [OpenPlaySessionController::class, 'index'])
        ->name('open_play.index');
    Route::get('/open-play/{session}', [OpenPlaySessionController::class, 'show'])
        ->name('open_play.show');
    Route::get('/open-play/{session}/teams', [OpenPlaySessionController::class, 'teamsIndex'])
        ->name('open_play.teams.index');
});

// Authenticated endpoints
Route::middleware(['auth:sanctum', 'account.active', 'throttle:api'])->group(function (): void {
    // Session CRUD (v2) — registered before compat.php, so these take over
    // create/update/delete from the legacy compat controller.
    Route::post('/open-play', [OpenPlaySessionController::class, 'store'])
        ->name('open_play.store');
    Route::patch('/open-play/{session}', [OpenPlaySessionController::class, 'update'])
        ->name('open_play.update');
    Route::delete('/open-play/{session}', [OpenPlaySessionController::class, 'destroy'])
        ->name('open_play.destroy');
    Route::post('/open-play/{session}/cancel', [OpenPlaySessionController::class, 'cancel'])
        ->name('open_play.cancel');

    // Lifecycle stage control (publish / open_registration / open_check_in / mark_ready).
    // NOTE: POST /open-play/{session}/publish is owned by the brackets module
    // (scoreboard publication) and is deliberately not re-registered here.
    Route::post('/open-play/{session}/lifecycle', [OpenPlaySessionController::class, 'lifecycle'])
        ->name('open_play.lifecycle');

    // Player registration (v2): self-register / self-withdraw with waitlisting.
    // join/leave/waitlist remain served by the compat action route for SPA parity.
    Route::post('/open-play/{session}/register', [OpenPlaySessionController::class, 'register'])
        ->name('open_play.register');
    Route::post('/open-play/{session}/withdraw', [OpenPlaySessionController::class, 'withdraw'])
        ->name('open_play.withdraw');

    // Fixed-partner teams (v2)
    Route::post('/open-play/{session}/teams', [OpenPlaySessionController::class, 'storeTeam'])
        ->name('open_play.teams.store');
    Route::delete('/open-play/{session}/teams/{team}', [OpenPlaySessionController::class, 'destroyTeam'])
        ->name('open_play.teams.destroy');

    // Session lifecycle
    Route::post('/open-play/{session}/start', [OpenPlaySessionController::class, 'start'])
        ->name('open_play.start');
    Route::post('/open-play/{session}/pause', [OpenPlaySessionController::class, 'pause'])
        ->name('open_play.pause');
    Route::post('/open-play/{session}/resume', [OpenPlaySessionController::class, 'resume'])
        ->name('open_play.resume');
    Route::post('/open-play/{session}/complete', [OpenPlaySessionController::class, 'complete'])
        ->name('open_play.complete');

    // Matchmaking
    Route::post('/open-play/{session}/matchmake', [OpenPlaySessionController::class, 'matchmake'])
        ->name('open_play.matchmake');
    Route::post('/open-play/{session}/manual-match', [OpenPlaySessionController::class, 'createManualMatch'])
        ->name('open_play.manual_match');

    // Dashboard & read endpoints
    Route::get('/open-play/{session}/dashboard', [OpenPlaySessionController::class, 'dashboard'])
        ->name('open_play.dashboard');
    Route::get('/open-play/{session}/court-status', [OpenPlaySessionController::class, 'courtStatus'])
        ->name('open_play.court_status');
    Route::get('/open-play/{session}/standings', [OpenPlaySessionController::class, 'standings'])
        ->name('open_play.standings');
    Route::get('/open-play/{session}/leaderboard', [OpenPlaySessionController::class, 'leaderboard'])
        ->name('open_play.leaderboard');
    Route::get('/open-play/{session}/share', [OpenPlaySessionController::class, 'shareInfo'])
        ->name('open_play.share');

    // Participant actions
    Route::post('/open-play/{session}/participants/{participant}/check-in', [OpenPlaySessionController::class, 'checkIn'])
        ->name('open_play.participant.check_in');
    Route::post('/open-play/{session}/participants/{participant}/rest', [OpenPlaySessionController::class, 'restParticipant'])
        ->name('open_play.participant.rest');
    Route::post('/open-play/{session}/participants/{participant}/return', [OpenPlaySessionController::class, 'returnParticipant'])
        ->name('open_play.participant.return');
    Route::post('/open-play/{session}/participants/{participant}/withdraw', [OpenPlaySessionController::class, 'withdrawParticipant'])
        ->name('open_play.participant.withdraw');

    // Match actions
    Route::post('/open-play/{session}/matches/{match}/call', [OpenPlaySessionController::class, 'callMatch'])
        ->name('open_play.match.call');
    Route::post('/open-play/{session}/matches/{match}/assign-court', [OpenPlaySessionController::class, 'assignCourt'])
        ->name('open_play.match.assign_court');
    Route::post('/open-play/{session}/matches/{match}/start', [OpenPlaySessionController::class, 'startMatch'])
        ->name('open_play.match.start');
    Route::post('/open-play/{session}/matches/{match}/score', [OpenPlaySessionController::class, 'scoreMatch'])
        ->name('open_play.match.score');
    Route::post('/open-play/{session}/matches/{match}/complete', [OpenPlaySessionController::class, 'completeMatch'])
        ->name('open_play.match.complete');
    Route::post('/open-play/{session}/matches/{match}/cancel', [OpenPlaySessionController::class, 'cancelMatch'])
        ->name('open_play.match.cancel');
});
