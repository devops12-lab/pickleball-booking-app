<?php

use App\Http\Controllers\Api\V1\FormDraftController;
use App\Http\Controllers\Api\V1\Public\ErrorReportController;
use App\Http\Controllers\Api\V1\Webhooks\TelegramBackupWebhookController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| CourtFlex API Routes
|--------------------------------------------------------------------------
|
| Role-based API route prefix architecture for CourtFlex.
| Centralized authentication is shared, with distinct namespaces
| and server-side authorization per primary user role.
|
*/

Route::prefix('v1')->group(function (): void {
    // --------------------------------------------------------------------
    // Functional Tournament & Open Play Brackets API (Kill-Switch Guarded)
    // Registered before compat.php so literal /publish, /unpublish, and
    // /matches/* paths take precedence over compat wildcard {action} routes.
    // --------------------------------------------------------------------
    Route::group([], base_path('routes/api/v1/brackets.php'));

    // --------------------------------------------------------------------
    // Open Play v2 REST API (new service-layer endpoints)
    // Registered before compat.php so literal paths take precedence
    // over compat wildcard {action} routes.
    // --------------------------------------------------------------------
    Route::group([], base_path('routes/api/v1/open-play.php'));

    // --------------------------------------------------------------------
    // SPA Compatibility API (/auth/login, /auth/logout, /me)
    // --------------------------------------------------------------------
    Route::group([], base_path('routes/api/v1/compat.php'));

    // --------------------------------------------------------------------
    // Public Discovery API (No authentication required)
    // --------------------------------------------------------------------
    Route::prefix('public')
        ->name('public.')
        ->group(base_path('routes/api/v1/public.php'));

    // --------------------------------------------------------------------
    // Internal Signed Webhooks (Hidden from public API docs)
    // --------------------------------------------------------------------
    Route::post('/webhooks/telegram/backup-bot', TelegramBackupWebhookController::class)
        ->middleware('throttle:60,1')
        ->name('webhooks.telegram.backup_bot');

    // --------------------------------------------------------------------
    // Frontend Error Ingestion (public, CSRF-exempt, heavily throttled)
    // --------------------------------------------------------------------
    Route::post('/errors', [ErrorReportController::class, 'store'])
        ->middleware('throttle:error-reporting')
        ->name('errors.ingest');

    // --------------------------------------------------------------------
    // System Admin API (Business Platform Admin: system_admin / super_admin)
    // --------------------------------------------------------------------
    Route::prefix('admin')
        ->name('admin.')
        ->group(base_path('routes/api/v1/admin.php'));

    // --------------------------------------------------------------------
    // System Operations Administrator API (Infrastructure: sysadmin)
    // --------------------------------------------------------------------
    Route::prefix('sysadmin')
        ->name('sysadmin.')
        ->group(base_path('routes/api/v1/sysadmin.php'));

    // --------------------------------------------------------------------
    // Facility Owner API
    // --------------------------------------------------------------------
    Route::prefix('owners')
        ->name('owners.')
        ->group(base_path('routes/api/v1/owners.php'));

    // --------------------------------------------------------------------
    // Facility Staff Operations API
    // --------------------------------------------------------------------
    Route::prefix('staff')
        ->name('staff.')
        ->group(base_path('routes/api/v1/staff.php'));

    // --------------------------------------------------------------------
    // Player API
    // --------------------------------------------------------------------
    Route::prefix('players')
        ->name('players.')
        ->group(base_path('routes/api/v1/players.php'));

    // --------------------------------------------------------------------
    // Club Manager / Organizer API
    // --------------------------------------------------------------------
    Route::prefix('organizers')
        ->name('organizers.')
        ->group(base_path('routes/api/v1/organizers.php'));

    // ----------------------------------------------------------------
    // Shared Authenticated API (any role)
    // ----------------------------------------------------------------
    Route::middleware(['auth:sanctum', 'account.active', 'throttle:api'])->group(function (): void {
        Route::prefix('form-drafts')->name('form_drafts.')->group(function (): void {
            Route::get('/', [FormDraftController::class, 'index'])->name('index');
            Route::post('/', [FormDraftController::class, 'store'])->name('store');
            Route::get('/{formDraft}', [FormDraftController::class, 'show'])->name('show');
            Route::patch('/{formDraft}', [FormDraftController::class, 'update'])->name('update');
            Route::delete('/{formDraft}', [FormDraftController::class, 'destroy'])->name('destroy');
        });
    });

    // ----------------------------------------------------------------
    // Offline-First Synchronization API (Kill-Switch Guarded)
    // ----------------------------------------------------------------
    Route::prefix('sync')
        ->name('sync.')
        ->group(base_path('routes/api/v1/sync.php'));
});
