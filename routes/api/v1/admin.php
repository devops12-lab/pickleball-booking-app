<?php

use App\Http\Controllers\Api\V1\Admin\AdminSettingsController;
use App\Http\Controllers\Api\V1\Admin\AnalyticsController;
use App\Http\Controllers\Api\V1\Admin\CeoAnalyticsController;
use App\Http\Controllers\Api\V1\Admin\ClubController as AdminClubController;
use App\Http\Controllers\Api\V1\Admin\DatabaseBackupController;
use App\Http\Controllers\Api\V1\Admin\DatabaseBackupLogController;
use App\Http\Controllers\Api\V1\Admin\DatabaseBackupScheduleController;
use App\Http\Controllers\Api\V1\Admin\PlatformPaymentMethodController;
use App\Http\Controllers\Api\V1\Admin\SubscriptionController;
use App\Http\Controllers\Api\V1\Admin\TenantController;
use App\Http\Controllers\Api\V1\Auth\AdminAuthController;
use App\Http\Controllers\Api\V1\Compat\AdminBillingController as CompatAdminBillingController;
use App\Http\Controllers\Api\V1\Compat\AdminDashboardController as CompatAdminDashboardController;
use App\Http\Controllers\Api\V1\Compat\AdminEmailSettingsController;
use App\Http\Controllers\Api\V1\Compat\AdminOrganizerController;
use App\Http\Controllers\Api\V1\Compat\AdminOrgController as CompatAdminOrgController;
use App\Http\Controllers\Api\V1\Compat\AdminRatingController;
use App\Http\Controllers\Api\V1\Compat\AdminUserController as CompatAdminUserController;
use App\Http\Controllers\Api\V1\Compat\AdvertisementController;
use App\Http\Controllers\Api\V1\Compat\CompetitionAdminController;
use App\Http\Controllers\Api\V1\Compat\NotificationController;
use App\Http\Controllers\Api\V1\Compat\PlatformController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| System Admin Authentication Routes (/api/v1/admin/auth/*)
|--------------------------------------------------------------------------
| Strictly restricted to email & password. NO Google login/registration.
*/
Route::prefix('auth')->name('auth.')->group(function (): void {
    Route::post('/login', [AdminAuthController::class, 'login'])->middleware('throttle:login')->name('login');
    Route::post('/forgot-password', [AdminAuthController::class, 'forgotPassword'])->middleware('throttle:forgot-password')->name('password.forgot');
    Route::post('/reset-password', [AdminAuthController::class, 'resetPassword'])->middleware('throttle:password-reset')->name('password.reset');

    Route::middleware(['auth:sanctum', 'account.active', 'role:system-admin', 'throttle:api'])->group(function (): void {
        Route::get('/me', [AdminAuthController::class, 'me'])->name('me');
        Route::post('/change-password', [AdminAuthController::class, 'changePassword'])->middleware('throttle:sensitive')->name('password.change');
        Route::post('/logout', [AdminAuthController::class, 'logout'])->name('logout');
        Route::post('/tokens/revoke-all', [AdminAuthController::class, 'revokeAll'])->name('tokens.revoke_all');
    });
});

/*
|--------------------------------------------------------------------------
| System Admin Business APIs (/api/v1/admin/*)
|--------------------------------------------------------------------------
*/
Route::middleware(['auth:sanctum', 'account.active', 'role:system-admin', 'throttle:api'])->group(function (): void {
    Route::get('/dashboard', [CompatAdminDashboardController::class, 'index'])->name('dashboard');

    // The Super Admin's own notification inbox, behind their bell.
    Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::post('/notifications/read-all', [NotificationController::class, 'readAll'])->name('notifications.read_all');
    Route::post('/notifications/{notification}/read', [NotificationController::class, 'read'])->name('notifications.read');

    // Group 21: disputed match results and result reversal.
    Route::get('/disputes', [CompetitionAdminController::class, 'disputes'])->name('disputes.index');
    Route::post('/matches/{match}/resolve', [CompetitionAdminController::class, 'resolve'])->name('matches.resolve');
    Route::post('/matches/{match}/reverse', [CompetitionAdminController::class, 'reverse'])->name('matches.reverse');

    // Group 24: rating list, manual corrections and editable ELO rules.
    Route::get('/ratings', [AdminRatingController::class, 'index'])->name('ratings.index');
    Route::get('/ratings/adjustments', [AdminRatingController::class, 'adjustments'])->name('ratings.adjustments');
    Route::post('/ratings/adjust', [AdminRatingController::class, 'adjust'])->name('ratings.adjust');
    Route::get('/rating-rules', [AdminRatingController::class, 'rules'])->name('rating_rules.show');
    Route::put('/rating-rules', [AdminRatingController::class, 'updateRules'])->name('rating_rules.update');

    // Group 17: the Super Admin portal's venues, clubs and user accounts.
    Route::get('/venues', [CompatAdminOrgController::class, 'venues'])->name('venues.index');
    Route::get('/venues/{venue}', [CompatAdminOrgController::class, 'venue'])->name('venues.show');
    Route::post('/venues/{venue}/decision', [CompatAdminOrgController::class, 'decideVenue'])->name('venues.decision');
    Route::get('/clubs', [CompatAdminOrgController::class, 'clubs'])->name('clubs.index');
    Route::get('/clubs/{club}', [CompatAdminOrgController::class, 'club'])->name('clubs.show');
    Route::post('/clubs/{club}/decision', [CompatAdminOrgController::class, 'decideClub'])->name('clubs.decision');
    Route::delete('/clubs/{club}', [CompatAdminOrgController::class, 'deleteClub'])->name('clubs.destroy');

    // Organizer sign-ups: an account cannot sign in until it is approved here.
    Route::get('/organizer-applications', [AdminOrganizerController::class, 'index'])->name('organizer_applications.index');
    Route::post('/organizer-applications/{application}/decision', [AdminOrganizerController::class, 'decide'])
        ->middleware('throttle:sensitive')
        ->name('organizer_applications.decision');
    // Group 18: plans, venue subscriptions, invoices and revenue.
    Route::get('/plans', [CompatAdminBillingController::class, 'plans'])->name('plans.index');
    Route::post('/plans', [CompatAdminBillingController::class, 'storePlan'])->name('plans.store');
    Route::patch('/plans/{code}', [CompatAdminBillingController::class, 'updatePlan'])->name('plans.update');
    Route::delete('/plans/{code}', [CompatAdminBillingController::class, 'destroyPlan'])
        ->middleware('throttle:sensitive')
        ->name('plans.destroy');
    Route::get('/subscriptions', [CompatAdminBillingController::class, 'subscriptions'])->name('billing.subscriptions.index');
    Route::get('/subscriptions/{subscription}', [CompatAdminBillingController::class, 'subscription'])->name('billing.subscriptions.show');
    Route::post('/subscriptions/{subscription}/extend-trial', [CompatAdminBillingController::class, 'extendTrial'])->name('billing.subscriptions.extend_trial');
    Route::post('/subscriptions/{subscription}/change-plan', [CompatAdminBillingController::class, 'changePlan'])->name('billing.subscriptions.change_plan');
    Route::post('/subscriptions/{subscription}/end-trial', [CompatAdminBillingController::class, 'endTrial'])->name('billing.subscriptions.end_trial');
    Route::get('/invoices', [CompatAdminBillingController::class, 'invoices'])->name('billing.invoices.index');
    Route::post('/invoices/{invoice}/mark-paid', [CompatAdminBillingController::class, 'markPaid'])->name('billing.invoices.mark_paid');
    Route::post('/invoices/{invoice}/void', [CompatAdminBillingController::class, 'voidInvoice'])->name('billing.invoices.void');
    Route::get('/revenue', [CompatAdminBillingController::class, 'revenue'])->name('billing.revenue');

    // Admin Club CRUD (list and show handled by CompatAdminOrgController above)
    Route::post('/clubs', [AdminClubController::class, 'store'])->middleware('throttle:resource-creation')->name('clubs.store');
    Route::patch('/clubs/{club}/admin', [AdminClubController::class, 'update'])->name('clubs.update');

    Route::get('/users', [CompatAdminUserController::class, 'index'])->name('users.index');
    Route::post('/users', [CompatAdminUserController::class, 'store'])
        ->middleware('throttle:resource-creation')
        ->name('users.store');
    Route::get('/users/{user}', [CompatAdminUserController::class, 'show'])->name('users.show');
    Route::patch('/users/{user}', [CompatAdminUserController::class, 'update'])->name('users.update');
    Route::delete('/users/{user}', [CompatAdminUserController::class, 'destroy'])->name('users.destroy');
    Route::patch('/users/{user}/status', [CompatAdminUserController::class, 'updateStatus'])->name('users.status');
    Route::post('/users/{user}/password-reset', [CompatAdminUserController::class, 'sendPasswordReset'])->name('users.password_reset');

    Route::get('/tenants', [TenantController::class, 'index'])->name('tenants.index');
    Route::post('/tenants', [TenantController::class, 'store'])->middleware('throttle:resource-creation')->name('tenants.store');
    Route::get('/tenants/{tenant}', [TenantController::class, 'show'])->name('tenants.show');
    Route::patch('/tenants/{tenant}/status', [TenantController::class, 'updateStatus'])->name('tenants.status');

    Route::get('/subscription-plans', [SubscriptionController::class, 'index'])->name('subscriptions.index');
    Route::post('/subscription-plans', [SubscriptionController::class, 'storePlan'])->middleware('throttle:resource-creation')->name('subscriptions.plans.store');
    Route::get('/subscription-plans/{code}', [SubscriptionController::class, 'showPlan'])->name('subscriptions.plans.show');
    Route::patch('/subscription-plans/{code}', [SubscriptionController::class, 'updatePlan'])->name('subscriptions.plans.update');
    Route::delete('/subscription-plans/{code}', [SubscriptionController::class, 'destroyPlan'])->name('subscriptions.plans.destroy');

    /*
    |--------------------------------------------------------------------------
    | Platform Payment Methods (/api/v1/admin/payment-methods)
    |--------------------------------------------------------------------------
    | Payment channels owners use to pay subscription invoices.
    */
    Route::prefix('payment-methods')->name('payment_methods.')->group(function (): void {
        Route::get('/', [PlatformPaymentMethodController::class, 'index'])->name('index');
        Route::post('/', [PlatformPaymentMethodController::class, 'store'])->middleware('throttle:resource-creation')->name('store');
        Route::get('/{paymentMethod}', [PlatformPaymentMethodController::class, 'show'])->whereNumber('paymentMethod')->name('show');
        Route::patch('/{paymentMethod}', [PlatformPaymentMethodController::class, 'update'])->whereNumber('paymentMethod')->name('update');
        Route::delete('/{paymentMethod}', [PlatformPaymentMethodController::class, 'destroy'])->whereNumber('paymentMethod')->name('destroy');
    });

    Route::get('/analytics', [AnalyticsController::class, 'analytics'])->name('analytics');

    /*
    |--------------------------------------------------------------------------
    | CEO Analytics Dashboard (/api/v1/admin/analytics/*)
    |--------------------------------------------------------------------------
    */
    Route::prefix('analytics')->name('analytics.')->group(function (): void {
        Route::get('/overview', [CeoAnalyticsController::class, 'overview'])->name('overview');
        Route::get('/users', [CeoAnalyticsController::class, 'users'])->name('users');
        Route::get('/facilities', [CeoAnalyticsController::class, 'facilities'])->name('facilities');
        Route::get('/bookings', [CeoAnalyticsController::class, 'bookings'])->name('bookings');
        Route::get('/revenue', [CeoAnalyticsController::class, 'revenue'])->name('revenue');
        Route::get('/subscriptions', [CeoAnalyticsController::class, 'subscriptions'])->name('subscriptions');
        Route::get('/clubs', [CeoAnalyticsController::class, 'clubs'])->name('clubs');
        Route::get('/tournaments', [CeoAnalyticsController::class, 'tournaments'])->name('tournaments');
    });

    // Group 19: the audit log, announcements and platform settings.
    Route::get('/audit-logs', [PlatformController::class, 'auditLogs'])->name('audit_logs');
    Route::get('/announcements', [PlatformController::class, 'adminAnnouncements'])->name('announcements.index');
    Route::post('/announcements', [PlatformController::class, 'storeAnnouncement'])->name('announcements.store');
    Route::patch('/announcements/{announcement}', [PlatformController::class, 'updateAnnouncement'])->name('announcements.update');
    Route::post('/announcements/{announcement}/end', [PlatformController::class, 'endAnnouncement'])->name('announcements.end');
    // Paid banners for the player home carousel.
    Route::get('/advertisements', [AdvertisementController::class, 'adminIndex'])->name('advertisements.index');
    Route::post('/advertisements', [AdvertisementController::class, 'store'])->name('advertisements.store');
    Route::patch('/advertisements/{advertisement}', [AdvertisementController::class, 'update'])->name('advertisements.update');
    Route::delete('/advertisements/{advertisement}', [AdvertisementController::class, 'destroy'])->name('advertisements.destroy');
    Route::get('/settings', [PlatformController::class, 'adminSettings'])->name('settings');
    Route::put('/settings', [PlatformController::class, 'updateSettings'])->name('settings.update');
    Route::get('/email-settings', [AdminEmailSettingsController::class, 'show'])->name('email_settings.show');
    Route::put('/email-settings', [AdminEmailSettingsController::class, 'update'])->name('email_settings.update');
    Route::post('/email-settings/test', [AdminEmailSettingsController::class, 'sendTest'])->name('email_settings.test');

    /*
    |--------------------------------------------------------------------------
    | Application Configuration (/api/v1/admin/settings/app, /settings/socials)
    |--------------------------------------------------------------------------
    */
    Route::prefix('settings')->name('app_settings.')->group(function (): void {
        Route::get('/app', [AdminSettingsController::class, 'getAppSettings'])->name('app');
        Route::put('/app', [AdminSettingsController::class, 'updateAppSettings'])->name('app.update');
        Route::get('/socials', [AdminSettingsController::class, 'getSocials'])->name('socials');
        Route::post('/socials', [AdminSettingsController::class, 'addSocial'])->name('socials.store');
        Route::put('/socials/{index}', [AdminSettingsController::class, 'updateSocial'])->whereNumber('index')->name('socials.update');
        Route::delete('/socials/{index}', [AdminSettingsController::class, 'removeSocial'])->whereNumber('index')->name('socials.destroy');
    });

    /*
    |--------------------------------------------------------------------------
    | Database Backup & Restore (/api/v1/admin/database-backups)
    |--------------------------------------------------------------------------
    */
    Route::prefix('database-backups')->name('database_backups.')->group(function (): void {
        Route::get('/', [DatabaseBackupController::class, 'index'])
            ->middleware('permission:database_backups.view')
            ->name('index');

        Route::post('/', [DatabaseBackupController::class, 'store'])
            ->middleware(['permission:database_backups.create', 'throttle:resource-creation'])
            ->name('store');

        Route::post('/upload', [DatabaseBackupController::class, 'upload'])
            ->middleware(['permission:database_backups.create', 'throttle:resource-creation'])
            ->name('upload');

        Route::post('/restore-upload', [DatabaseBackupController::class, 'restoreUploaded'])
            ->middleware(['permission:database_backups.create', 'permission:database_backups.restore', 'throttle:sensitive'])
            ->name('restore_upload');

        Route::get('/monitoring', [DatabaseBackupController::class, 'monitoring'])
            ->middleware('permission:database_backups.view')
            ->name('monitoring');

        Route::get('/operations', [DatabaseBackupLogController::class, 'restores'])
            ->middleware('permission:database_backups.view')
            ->name('operations.index');

        Route::get('/operations/{restoreLog}', [DatabaseBackupLogController::class, 'showRestore'])
            ->middleware('permission:database_backups.view')
            ->whereNumber('restoreLog')
            ->name('operations.show');

        Route::get('/audit-logs', [DatabaseBackupLogController::class, 'auditLogs'])
            ->middleware('permission:database_backups.view')
            ->name('audit_logs');

        Route::get('/{backup}', [DatabaseBackupController::class, 'show'])
            ->middleware('permission:database_backups.view')
            ->whereNumber('backup')
            ->name('show');

        Route::get('/{backup}/download', [DatabaseBackupController::class, 'download'])
            ->middleware(['permission:database_backups.view', 'throttle:sensitive'])
            ->whereNumber('backup')
            ->name('download');

        Route::post('/{backup}/restore', [DatabaseBackupController::class, 'restore'])
            ->middleware(['permission:database_backups.restore', 'throttle:sensitive'])
            ->whereNumber('backup')
            ->name('restore');

        Route::delete('/{backup}', [DatabaseBackupController::class, 'destroy'])
            ->middleware('permission:database_backups.delete')
            ->whereNumber('backup')
            ->name('destroy');
    });

    Route::prefix('backup-schedules')->name('database_backups.schedules.')->group(function (): void {
        Route::get('/', [DatabaseBackupScheduleController::class, 'index'])
            ->middleware('permission:database_backups.manage_schedule')
            ->name('index');

        Route::patch('/{schedule}', [DatabaseBackupScheduleController::class, 'update'])
            ->middleware('permission:database_backups.manage_schedule')
            ->whereNumber('schedule')
            ->name('update');

        Route::post('/{schedule}/run', [DatabaseBackupScheduleController::class, 'run'])
            ->middleware(['permission:database_backups.create', 'throttle:resource-creation'])
            ->whereNumber('schedule')
            ->name('run');
    });
});
