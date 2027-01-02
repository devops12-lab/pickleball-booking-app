<?php

use App\Http\Controllers\Api\V1\Admin\DatabaseBackupController;
use App\Http\Controllers\Api\V1\Admin\DatabaseBackupLogController;
use App\Http\Controllers\Api\V1\Admin\DatabaseBackupScheduleController;
use App\Http\Controllers\Api\V1\Sysadmin\SystemConfigController;
use App\Http\Controllers\Api\V1\Sysadmin\SystemErrorLogController;
use App\Http\Controllers\Api\V1\Sysadmin\SystemHealthController;
use App\Http\Controllers\Api\V1\Sysadmin\SystemLogController;
use App\Http\Controllers\Api\V1\Sysadmin\SystemOperationsController;
use App\Http\Controllers\Api\V1\Sysadmin\SystemUserController;
use App\Http\Controllers\ApiDocumentationController;
use App\Http\Controllers\DataModelDocumentationController;
use App\Http\Controllers\PublicBracketShareController;
use App\Http\Controllers\SearchAndSharingController;
use App\Http\Controllers\SysadminPanelController;
use App\Http\Controllers\WorkflowDocumentationController;
use App\Http\Middleware\EnsureBracketsEnabled;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    abort(404);
});

Route::get('/'.config('api-docs.path', 'docs-api-endpoints'), ApiDocumentationController::class)
    ->middleware(config('api-docs.middleware', []))
    ->name('api-docs');

Route::get('/'.config('data-model-docs.path', 'docs-data-model'), DataModelDocumentationController::class)
    ->middleware(config('data-model-docs.middleware', []))
    ->name('data-model-docs');

Route::prefix(config('workflow-docs.path', 'docs-work-flow'))
    ->middleware(config('workflow-docs.middleware', []))
    ->controller(WorkflowDocumentationController::class)
    ->group(function (): void {
        Route::get('/', 'index')->name('workflow-docs');
        Route::get('/documents/{document}', 'show')
            ->where('document', '[a-z0-9]+(?:[-\/][a-z0-9]+)*')
            ->name('workflow-docs.document');
    });

/*
|--------------------------------------------------------------------------
| System Operations Administrator Panel (/sysadmin/panel)
|--------------------------------------------------------------------------
*/
Route::prefix('sysadmin')->group(function (): void {
    Route::redirect('/', '/sysadmin/panel')->name('sysadmin.home');
    Route::get('/login', [SysadminPanelController::class, 'showLogin'])->name('sysadmin.panel.login');
    Route::post('/login', [SysadminPanelController::class, 'login'])
        ->middleware('throttle:login')
        ->name('sysadmin.panel.login.submit');
    Route::post('/logout', [SysadminPanelController::class, 'logout'])
        ->middleware('auth:sysadmin')
        ->name('sysadmin.panel.logout');
    Route::get('/panel', [SysadminPanelController::class, 'index'])
        ->middleware(['auth:sysadmin', 'account.active', 'role:sysadmin'])
        ->name('sysadmin.panel');

    // Same-origin web-session JSON endpoints used by the Blade panel (works on
    // Herd *.test, localhost, and production without SANCTUM_STATEFUL_DOMAINS).
    Route::prefix('panel/api')
        ->middleware(['auth:sysadmin', 'account.active', 'role:sysadmin', 'throttle:api'])
        ->name('sysadmin.panel.api.')
        ->group(function (): void {
            Route::get('/dashboard', [SystemHealthController::class, 'dashboard'])->name('dashboard');
            Route::get('/health', [SystemHealthController::class, 'index'])->name('health');

            Route::get('/logs/audit', [SystemLogController::class, 'audit'])->name('logs.audit');
            Route::get('/logs/email', [SystemLogController::class, 'email'])->name('logs.email');
            Route::get('/logs/backups', [SystemLogController::class, 'backups'])->name('logs.backups');
            Route::get('/logs/application', [SystemLogController::class, 'application'])->name('logs.application');

            Route::get('/error-logs', [SystemErrorLogController::class, 'index'])->name('error_logs.index');
            Route::get('/error-logs/{errorLog}', [SystemErrorLogController::class, 'show'])->whereNumber('errorLog')->name('error_logs.show');
            Route::delete('/error-logs/{errorLog}', [SystemErrorLogController::class, 'destroy'])->whereNumber('errorLog')->name('error_logs.destroy');
            Route::post('/error-logs/clear', [SystemErrorLogController::class, 'clear'])->middleware('throttle:sensitive')->name('error_logs.clear');

            Route::get('/users', [SystemUserController::class, 'index'])->name('users.index');
            Route::get('/users/venues', [SystemUserController::class, 'venues'])->name('users.venues');
            Route::post('/users', [SystemUserController::class, 'store'])->middleware('throttle:resource-creation')->name('users.store');
            Route::get('/users/{user}', [SystemUserController::class, 'show'])->whereNumber('user')->name('users.show');
            Route::patch('/users/{user}', [SystemUserController::class, 'update'])->whereNumber('user')->name('users.update');
            Route::patch('/users/{user}/status', [SystemUserController::class, 'updateStatus'])->middleware('throttle:sensitive')->whereNumber('user')->name('users.status');
            Route::delete('/users/{user}', [SystemUserController::class, 'destroy'])->middleware('throttle:sensitive')->whereNumber('user')->name('users.destroy');

            Route::get('/config', [SystemConfigController::class, 'show'])->name('config.show');
            Route::patch('/config', [SystemConfigController::class, 'update'])->middleware('throttle:sensitive')->name('config.update');
            Route::post('/config/reset', [SystemConfigController::class, 'reset'])->middleware('throttle:sensitive')->name('config.reset');
            Route::post('/config/test-email', [SystemConfigController::class, 'sendTestEmail'])->middleware('throttle:sensitive')->name('config.test_email');
            Route::get('/config/env-docker-template', [SystemConfigController::class, 'envDockerTemplate'])->name('config.env_template');

            Route::post('/ops/cache-clear', [SystemOperationsController::class, 'clearCache'])->middleware('throttle:sensitive')->name('ops.cache_clear');
            Route::get('/ops/failed-jobs', [SystemOperationsController::class, 'failedJobs'])->name('ops.failed_jobs.index');
            Route::post('/ops/failed-jobs/{id}/retry', [SystemOperationsController::class, 'retryFailedJob'])->middleware('throttle:sensitive')->name('ops.failed_jobs.retry');
            Route::delete('/ops/failed-jobs/{id}', [SystemOperationsController::class, 'forgetFailedJob'])->middleware('throttle:sensitive')->name('ops.failed_jobs.forget');
            Route::post('/ops/audit-logs/prune', [SystemOperationsController::class, 'pruneAuditLogs'])->middleware('throttle:sensitive')->name('ops.audit_logs.prune');
            Route::post('/ops/backups/weekly-report', [SystemOperationsController::class, 'sendWeeklyBackupReport'])->middleware('throttle:sensitive')->name('ops.backups.weekly_report');
            Route::post('/ops/backups/sweep', [SystemOperationsController::class, 'sweepOrphanedBackups'])->middleware('throttle:sensitive')->name('ops.backups.sweep');

            Route::get('/database-backups', [DatabaseBackupController::class, 'index'])->name('database_backups.index');
            Route::post('/database-backups', [DatabaseBackupController::class, 'store'])->middleware('throttle:resource-creation')->name('database_backups.store');
            Route::get('/database-backups/{backup}/download', [DatabaseBackupController::class, 'download'])->middleware('throttle:sensitive')->whereNumber('backup')->name('database_backups.download');
            Route::post('/database-backups/{backup}/restore', [DatabaseBackupController::class, 'restore'])->middleware('throttle:sensitive')->whereNumber('backup')->name('database_backups.restore');
            Route::delete('/database-backups/{backup}', [DatabaseBackupController::class, 'destroy'])->whereNumber('backup')->name('database_backups.destroy');

            Route::get('/backup-schedules', [DatabaseBackupScheduleController::class, 'index'])->name('backup_schedules.index');
            Route::patch('/backup-schedules/{schedule}', [DatabaseBackupScheduleController::class, 'update'])->whereNumber('schedule')->name('backup_schedules.update');
            Route::post('/backup-schedules/{schedule}/run', [DatabaseBackupScheduleController::class, 'run'])->middleware('throttle:resource-creation')->whereNumber('schedule')->name('backup_schedules.run');

            Route::get('/database-restores', [DatabaseBackupLogController::class, 'restores'])->name('database_restores.index');
            Route::post('/database-restores/bulk-delete', [DatabaseBackupLogController::class, 'bulkDestroyRestores'])->middleware('throttle:sensitive')->name('database_restores.bulk_destroy');
            Route::delete('/database-restores/{restoreLog}', [DatabaseBackupLogController::class, 'destroyRestore'])->middleware('throttle:sensitive')->whereNumber('restoreLog')->name('database_restores.destroy');

            Route::post('/database-backups/bulk-delete', [DatabaseBackupController::class, 'bulkDestroy'])->middleware('throttle:sensitive')->name('database_backups.bulk_destroy');
        });
});

/*
|--------------------------------------------------------------------------
| Public Bracket Social Sharing Open Graph Previews (Kill-Switch Guarded)
|--------------------------------------------------------------------------
*/
Route::prefix('share')
    ->middleware([EnsureBracketsEnabled::class, 'throttle:public-api'])
    ->group(function (): void {
        Route::get('/tournaments/{slug}/bracket', [PublicBracketShareController::class, 'tournament'])
            ->name('share.tournament.bracket');
        Route::get('/open-play/{slug}/matches', [PublicBracketShareController::class, 'openPlay'])
            ->name('share.open_play.matches');
    });

/*
|--------------------------------------------------------------------------
| Search engines and link previews
|--------------------------------------------------------------------------
| Reached through the web server's own rules (CourtFlex deploy/nginx). No
| session or cookies: only machines ask, and the answer is the same for all.
*/
Route::prefix('share')
    ->withoutMiddleware('web')
    ->middleware('throttle:public-api')
    ->controller(SearchAndSharingController::class)
    ->group(function (): void {
        Route::get('/sitemap.xml', 'sitemap')->name('share.sitemap');
        Route::get('/preview/{path?}', 'preview')->where('path', '.*')->name('share.preview');
    });
