<?php

use App\Http\Controllers\Api\V1\Compat\EventShareController;
use App\Http\Controllers\Api\V1\EventDiscussionController;
use App\Http\Controllers\Api\V1\EventInviteController;
use App\Http\Controllers\Api\V1\EventReportController;
use App\Http\Controllers\Api\V1\OpenPlayCourtController;
use App\Http\Controllers\Api\V1\OpenPlayCourtSearchController;
use App\Http\Controllers\Api\V1\OpenPlayGroupController;
use App\Http\Controllers\Api\V1\OpenPlayPlayoffController;
use App\Http\Controllers\Api\V1\OpenPlayRegistrationController;
use App\Http\Controllers\Api\V1\OpenPlayScheduleController;
use App\Http\Controllers\Api\V1\OpenPlaySessionController;
use App\Http\Controllers\Api\V1\OpenPlaySetupController;
use App\Http\Controllers\Api\V1\UmpireAssignmentController;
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

// Free courts to host on. Registered first, or "court-search" would be read as a session.
Route::middleware(['auth:sanctum', 'account.active', 'throttle:resource-creation'])
    ->get('/open-play/court-search', OpenPlayCourtSearchController::class)
    ->name('open_play.court_search');

// Public, login-free endpoints
Route::middleware(['throttle:live-board'])->group(function (): void {
    Route::get('/public/open-play/{slug}/live', [OpenPlaySessionController::class, 'publicLive'])
        ->name('open_play.public.live');

    // Session browsing (auth is optional; joined/hosted scopes need a signed-in viewer)
    Route::get('/open-play', [OpenPlaySessionController::class, 'index'])
        ->name('open_play.index');
    Route::get('/open-play/{session}', [OpenPlaySessionController::class, 'show'])
        ->name('open_play.show');
    Route::get('/open-play/{session}/teams', [OpenPlaySessionController::class, 'teamsIndex'])
        ->name('open_play.teams.index');
    Route::get('/open-play/{session}/schedule', [OpenPlayScheduleController::class, 'show'])
        ->name('open_play.schedule.show');
    Route::get('/events/{type}/{event}/report', [EventReportController::class, 'show'])
        ->whereIn('type', ['open_play', 'tournament'])->name('events.report');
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

    // Cover photo, co-hosts, and the same session on other dates
    Route::post('/open-play/{session}/cover', [OpenPlaySetupController::class, 'saveCover'])->middleware('throttle:resource-creation')
        ->name('open_play.cover.save');
    Route::delete('/open-play/{session}/cover', [OpenPlaySetupController::class, 'removeCover'])
        ->name('open_play.cover.remove');
    Route::post('/open-play/{session}/co-hosts', [OpenPlaySetupController::class, 'addCoHost'])->middleware('throttle:resource-creation')
        ->name('open_play.co_hosts.add');
    Route::delete('/open-play/{session}/co-hosts/{user}', [OpenPlaySetupController::class, 'removeCoHost'])
        ->name('open_play.co_hosts.remove');
    Route::post('/open-play/{session}/copies/check', [OpenPlaySetupController::class, 'checkCopies'])
        ->name('open_play.copies.check');
    Route::post('/open-play/{session}/copies', [OpenPlaySetupController::class, 'copy'])->middleware('throttle:resource-creation')
        ->name('open_play.copies.store');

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

    // Requests, the waitlist, guests and receipts
    Route::post('/open-play/{session}/guests', [OpenPlayRegistrationController::class, 'addGuest'])->middleware('throttle:resource-creation')
        ->name('open_play.guests.store');
    Route::get('/open-play/{session}/payments', [OpenPlayRegistrationController::class, 'payments'])
        ->name('open_play.payments');
    Route::get('/open-play/{session}/payments/export', [OpenPlayRegistrationController::class, 'exportPayments'])
        ->name('open_play.payments.export');
    Route::get('/open-play/{session}/receipts/{payment}', [OpenPlayRegistrationController::class, 'receipt'])
        ->whereNumber('payment')->name('open_play.receipts.show');

    // Fixed-partner teams (v2)
    Route::scopeBindings()->group(function (): void {
        Route::post('/open-play/{session}/teams/pair-rest', [OpenPlaySessionController::class, 'pairRest'])->middleware('offline.hold')
            ->name('open_play.teams.pair_rest');
        Route::post('/open-play/{session}/teams', [OpenPlaySessionController::class, 'storeTeam'])->middleware('offline.hold')
            ->name('open_play.teams.store');
        Route::delete('/open-play/{session}/teams/{team}', [OpenPlaySessionController::class, 'destroyTeam'])
            ->name('open_play.teams.destroy');
    });

    // Private and link-only events, and the conversation inside every event
    Route::prefix('/events/{type}/{event}')->whereIn('type', ['open_play', 'tournament'])->name('events.')->group(function (): void {
        Route::get('/invites', [EventInviteController::class, 'index'])->name('invites.index');
        Route::post('/invites', [EventInviteController::class, 'store'])->middleware('throttle:resource-creation')->name('invites.store');
        Route::delete('/invites/{user}', [EventInviteController::class, 'destroy'])->whereNumber('user')->name('invites.destroy');
        Route::get('/messages', [EventDiscussionController::class, 'index'])->name('messages.index');
        Route::post('/messages', [EventDiscussionController::class, 'store'])->middleware('throttle:feed-comment')->name('messages.store');
        Route::post('/messages/read', [EventDiscussionController::class, 'read'])->name('messages.read');
        Route::delete('/messages/{message}', [EventDiscussionController::class, 'destroy'])->whereNumber('message')->name('messages.destroy');
        Route::post('/messages/{message}/restore', [EventDiscussionController::class, 'restore'])->whereNumber('message')->name('messages.restore');
        Route::match(['put', 'delete'], '/muted/{user}', [EventDiscussionController::class, 'mute'])->whereNumber('user')->name('muted');
    });
    Route::get('/open-play/{session}/completion', [EventReportController::class, 'checks'])
        ->name('open_play.completion');

    // Session lifecycle
    // Skill groups: their courts, rules and players
    Route::put('/open-play/{session}/groups', [OpenPlayGroupController::class, 'save'])->middleware('offline.hold')
        ->name('open_play.groups.save');
    Route::post('/open-play/{session}/groups/place', [OpenPlayGroupController::class, 'place'])->middleware('offline.hold')
        ->name('open_play.groups.place');

    // Round-robin schedule: preview, save or rebuild, stop following
    Route::post('/open-play/{session}/schedule/preview', [OpenPlayScheduleController::class, 'preview'])
        ->name('open_play.schedule.preview');
    Route::put('/open-play/{session}/schedule', [OpenPlayScheduleController::class, 'save'])->middleware('offline.hold')
        ->name('open_play.schedule.save');
    Route::delete('/open-play/{session}/schedule', [OpenPlayScheduleController::class, 'destroy'])->middleware('offline.hold')
        ->name('open_play.schedule.destroy');
    Route::post('/open-play/{session}/schedule/matches/{slot}/{action}', [OpenPlayScheduleController::class, 'act'])
        ->whereIn('action', ['play', 'skip', 'restore'])->middleware('offline.hold')
        ->name('open_play.schedule.act');

    Route::post('/open-play/{session}/start', [OpenPlaySessionController::class, 'start'])->middleware('offline.hold')
        ->name('open_play.start');
    Route::post('/open-play/{session}/pause', [OpenPlaySessionController::class, 'pause'])->middleware('offline.hold')
        ->name('open_play.pause');
    Route::post('/open-play/{session}/resume', [OpenPlaySessionController::class, 'resume'])->middleware('offline.hold')
        ->name('open_play.resume');
    Route::post('/open-play/{session}/complete', [OpenPlaySessionController::class, 'complete'])->middleware('offline.hold')
        ->name('open_play.complete');

    // Matchmaking
    Route::post('/open-play/validate-config', [OpenPlayPlayoffController::class, 'validateConfig'])
        ->name('open_play.validate_config');
    Route::post('/open-play/{session}/matchmake', [OpenPlaySessionController::class, 'matchmake'])->middleware('offline.hold')
        ->name('open_play.matchmake');
    Route::post('/open-play/{session}/manual-match', [OpenPlaySessionController::class, 'createManualMatch'])->middleware('offline.hold')
        ->name('open_play.manual_match');

    // Automation, Qualifying & Playoffs
    Route::patch('/open-play/{session}/automation', [OpenPlayPlayoffController::class, 'updateAutomation'])->middleware('offline.hold')
        ->name('open_play.automation.update');
    Route::get('/open-play/{session}/recommendations', [OpenPlayPlayoffController::class, 'recommendations'])
        ->name('open_play.recommendations.index');
    Route::get('/open-play/{session}/qualifying-status', [OpenPlayPlayoffController::class, 'qualifyingStatus'])
        ->name('open_play.qualifying.status');
    Route::post('/open-play/{session}/freeze-qualifying', [OpenPlayPlayoffController::class, 'freezeQualifying'])
        ->name('open_play.qualifying.freeze');
    Route::post('/open-play/{session}/playoffs/teams', [OpenPlayPlayoffController::class, 'generatePlayoffTeams'])
        ->name('open_play.playoffs.teams');
    Route::put('/open-play/{session}/playoffs/teams', [OpenPlayPlayoffController::class, 'choosePlayoffTeams'])
        ->name('open_play.playoffs.teams.choose');
    Route::post('/open-play/{session}/playoffs/teams/swap', [OpenPlayPlayoffController::class, 'swapPlayoffPlayers'])
        ->name('open_play.playoffs.teams.swap');
    Route::post('/open-play/{session}/playoffs/bracket', [OpenPlayPlayoffController::class, 'generatePlayoffBracket'])
        ->name('open_play.playoffs.bracket');
    Route::get('/open-play/{session}/playoffs/bracket', [OpenPlayPlayoffController::class, 'bracket'])
        ->name('open_play.playoffs.show');
    Route::get('/open-play/{session}/automation-logs', [OpenPlayPlayoffController::class, 'automationLogs'])
        ->name('open_play.automation.logs');

    // Dashboard & read endpoints
    Route::get('/open-play/{session}/dashboard', [OpenPlaySessionController::class, 'dashboard'])
        ->name('open_play.dashboard');
    // A player in the session: only where they are right now (on court, up next or their queue place).
    Route::get('/open-play/{session}/my-status', [OpenPlaySessionController::class, 'myStatus'])
        ->name('open_play.my_status');
    Route::get('/open-play/{session}/court-status', [OpenPlaySessionController::class, 'courtStatus'])
        ->name('open_play.court_status');
    Route::get('/open-play/{session}/standings', [OpenPlaySessionController::class, 'standings'])
        ->name('open_play.standings');
    Route::get('/open-play/{session}/leaderboard', [OpenPlaySessionController::class, 'leaderboard'])
        ->name('open_play.leaderboard');
    Route::get('/open-play/{session}/share', [OpenPlaySessionController::class, 'shareInfo'])
        ->name('open_play.share');
    Route::patch('/open-play/{session}/share', [EventShareController::class, 'updateSession'])
        ->name('open_play.share.update');
    Route::get('/tournaments/{tournament}/share', [EventShareController::class, 'showTournament'])
        ->name('tournaments.share');
    Route::patch('/tournaments/{tournament}/share', [EventShareController::class, 'updateTournament'])
        ->name('tournaments.share.update');
    // Umpires: their own courts and matches, and an event's umpire history.
    Route::get('/umpire/assignments', [UmpireAssignmentController::class, 'index'])
        ->name('umpire.assignments');
    Route::get('/open-play/{session}/umpires', [UmpireAssignmentController::class, 'sessionHistory'])
        ->name('open_play.umpires');
    Route::get('/tournaments/{tournament}/umpires', [UmpireAssignmentController::class, 'tournamentIndex'])
        ->name('tournaments.umpires');
    Route::get('/tournaments/{tournament}/umpires/candidates', [UmpireAssignmentController::class, 'tournamentCandidates'])
        ->name('tournaments.umpires.candidates');
    Route::patch('/tournaments/{tournament}/courts/{court}/umpire', [UmpireAssignmentController::class, 'assignTournamentCourt'])
        ->name('tournaments.court.umpire');
    Route::get('/open-play/{session}/eligible-scorers', [OpenPlaySessionController::class, 'eligibleScorers'])
        ->name('open_play.eligible_scorers');
    Route::get('/open-play/{session}/courts/{court}/live-match', [OpenPlaySessionController::class, 'courtLiveMatch'])
        ->name('open_play.court.live_match');
    Route::patch('/open-play/{session}/courts/{court}/status', [OpenPlayCourtController::class, 'updateStatus'])->middleware('offline.hold')
        ->name('api.v1.open-play.courts.status');
    Route::patch('/open-play/{session}/courts/{court}/scorer', [OpenPlaySessionController::class, 'assignCourtScorer'])->middleware('offline.hold')
        ->name('open_play.court.assign_scorer');

    // Nested participant & match actions: enforce parent-child route binding scope to prevent cross-session IDOR.
    Route::scopeBindings()->group(function (): void {
        Route::post('/open-play/{session}/recommendations/{match}/approve', [OpenPlayPlayoffController::class, 'approveRecommendation'])->middleware('offline.hold')
            ->name('open_play.recommendations.approve');
        Route::post('/open-play/{session}/recommendations/{match}/dismiss', [OpenPlayPlayoffController::class, 'dismissRecommendation'])->middleware('offline.hold')
            ->name('open_play.recommendations.dismiss');

        Route::patch('/open-play/{session}/matches/{match}/scorer', [OpenPlaySessionController::class, 'assignMatchScorer'])->middleware('offline.hold')
            ->name('open_play.match.assign_scorer');

        // Participant actions
        Route::post('/open-play/{session}/participants/{participant}/approve', [OpenPlayRegistrationController::class, 'approve'])
            ->name('open_play.participant.approve');
        Route::post('/open-play/{session}/participants/{participant}/decline', [OpenPlayRegistrationController::class, 'decline'])
            ->name('open_play.participant.decline');
        Route::post('/open-play/{session}/participants/{participant}/promote', [OpenPlayRegistrationController::class, 'promote'])
            ->name('open_play.participant.promote');
        Route::post('/open-play/{session}/participants/{participant}/offer', [OpenPlayRegistrationController::class, 'offer'])
            ->name('open_play.participant.offer');
        Route::put('/open-play/{session}/participants/{participant}/waitlist-position', [OpenPlayRegistrationController::class, 'reorder'])
            ->name('open_play.participant.reorder');
        Route::post('/open-play/{session}/participants/{participant}/replace', [OpenPlayRegistrationController::class, 'replace'])->middleware('offline.hold')
            ->name('open_play.participant.replace');
        Route::post('/open-play/{session}/participants/{participant}/accept', [OpenPlayRegistrationController::class, 'accept'])
            ->name('open_play.participant.accept');
        Route::post('/open-play/{session}/participants/{participant}/give-up', [OpenPlayRegistrationController::class, 'giveUp'])
            ->name('open_play.participant.give_up');
        Route::post('/open-play/{session}/participants/{participant}/receipt', [OpenPlayRegistrationController::class, 'sendReceipt'])->middleware('throttle:resource-creation')
            ->name('open_play.participant.receipt');
        Route::post('/open-play/{session}/participants/{participant}/check-in', [OpenPlaySessionController::class, 'checkIn'])
            ->name('open_play.participant.check_in');
        Route::post('/open-play/{session}/participants/{participant}/move-up', [OpenPlaySessionController::class, 'moveUpParticipant'])->middleware('offline.hold')
            ->name('open_play.participant.move_up');
        Route::post('/open-play/{session}/participants/{participant}/rest', [OpenPlaySessionController::class, 'restParticipant'])
            ->name('open_play.participant.rest');
        Route::post('/open-play/{session}/participants/{participant}/return', [OpenPlaySessionController::class, 'returnParticipant'])
            ->name('open_play.participant.return');
        Route::post('/open-play/{session}/participants/{participant}/withdraw', [OpenPlaySessionController::class, 'withdrawParticipant'])
            ->name('open_play.participant.withdraw');

        Route::put('/open-play/{session}/participants/{participant}/group', [OpenPlayGroupController::class, 'assign'])->middleware('offline.hold')
            ->name('open_play.participant.group');

        // Match actions
        Route::post('/open-play/{session}/matches/{match}/call', [OpenPlaySessionController::class, 'callMatch'])->middleware('offline.hold')
            ->name('open_play.match.call');
        Route::post('/open-play/{session}/matches/{match}/assign-court', [OpenPlaySessionController::class, 'assignCourt'])->middleware('offline.hold')
            ->name('open_play.match.assign_court');
        Route::post('/open-play/{session}/matches/{match}/start', [OpenPlaySessionController::class, 'startMatch'])->middleware('offline.hold')
            ->name('open_play.match.start');
        Route::post('/open-play/{session}/matches/{match}/score', [OpenPlaySessionController::class, 'scoreMatch'])->middleware('offline.hold')
            ->name('open_play.match.score');
        Route::post('/open-play/{session}/matches/{match}/complete', [OpenPlaySessionController::class, 'completeMatch'])->middleware('offline.hold')
            ->name('open_play.match.complete');
        Route::post('/open-play/{session}/matches/{match}/cancel', [OpenPlaySessionController::class, 'cancelMatch'])->middleware('offline.hold')
            ->name('open_play.match.cancel');

        // Changing a final result: the host corrects it, players and umpires ask for it
        Route::post('/open-play/{session}/matches/{match}/corrections', [OpenPlaySessionController::class, 'correctMatch'])
            ->name('open_play.match.correct');
        Route::post('/open-play/{session}/matches/{match}/correction-requests', [OpenPlaySessionController::class, 'requestMatchCorrection'])
            ->name('open_play.match.request_correction');
        Route::post('/open-play/{session}/matches/{match}/submissions/{submission}/review', [OpenPlaySessionController::class, 'reviewMatchSubmission'])
            ->name('open_play.match.review_submission');
    });
});
