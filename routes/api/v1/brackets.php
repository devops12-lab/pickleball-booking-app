<?php

use App\Http\Controllers\Api\V1\OpenPlayBracketController;
use App\Http\Controllers\Api\V1\TournamentBracketController;
use App\Http\Middleware\EnsureBracketsEnabled;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Functional Tournament & Open Play Bracket Routes (Kill-Switch Guarded)
|--------------------------------------------------------------------------
*/

Route::middleware([EnsureBracketsEnabled::class])->group(function (): void {
    // Public, login-free, read-only bracket & scoreboard endpoints
    Route::middleware(['throttle:public-api'])->group(function (): void {
        Route::get('/public/tournaments/{slug}/bracket', [TournamentBracketController::class, 'publicShow'])
            ->name('brackets.public.tournament');
        Route::get('/public/open-play/{slug}/matches', [OpenPlayBracketController::class, 'publicShow'])
            ->name('brackets.public.open_play');
    });

    // Authenticated Organizer / Staff management endpoints
    Route::middleware(['auth:sanctum', 'account.active', 'throttle:api'])->group(function (): void {
        // Tournament Brackets
        Route::post('/tournaments/{tournament}/bracket/generate', [TournamentBracketController::class, 'generate'])
            ->name('brackets.tournament.generate');
        Route::get('/tournaments/{tournament}/bracket', [TournamentBracketController::class, 'show'])
            ->name('brackets.tournament.show');
        Route::patch('/tournaments/{tournament}/bracket/settings', [TournamentBracketController::class, 'updateSettings'])
            ->name('brackets.tournament.settings');
        Route::post('/tournaments/{tournament}/matches/{match}/result', [TournamentBracketController::class, 'submitResult'])
            ->name('brackets.tournament.match.result');
        Route::post('/tournaments/{tournament}/matches/{match}/dispute', [TournamentBracketController::class, 'dispute'])
            ->name('brackets.tournament.match.dispute');
        Route::post('/tournaments/{tournament}/publish', [TournamentBracketController::class, 'publish'])
            ->name('brackets.tournament.publish');
        Route::post('/tournaments/{tournament}/unpublish', [TournamentBracketController::class, 'unpublish'])
            ->name('brackets.tournament.unpublish');

        // Open Play Match Brackets
        Route::post('/open-play/{session}/matches/generate', [OpenPlayBracketController::class, 'generate'])
            ->name('brackets.open_play.generate');
        Route::get('/open-play/{session}/matches', [OpenPlayBracketController::class, 'index'])
            ->name('brackets.open_play.index');
        Route::post('/open-play/{session}/matches/{match}/result', [OpenPlayBracketController::class, 'submitResult'])
            ->name('brackets.open_play.match.result');
        Route::post('/open-play/{session}/matches/{match}/rotate', [OpenPlayBracketController::class, 'rotate'])
            ->name('brackets.open_play.match.rotate');
        Route::post('/open-play/{session}/publish', [OpenPlayBracketController::class, 'publish'])
            ->name('brackets.open_play.publish');
        Route::post('/open-play/{session}/unpublish', [OpenPlayBracketController::class, 'unpublish'])
            ->name('brackets.open_play.unpublish');
    });
});
