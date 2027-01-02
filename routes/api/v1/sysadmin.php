<?php

use App\Http\Controllers\Api\V1\Admin\DatabaseBackupController;
use App\Http\Controllers\Api\V1\Admin\DatabaseBackupLogController;
use App\Http\Controllers\Api\V1\Admin\DatabaseBackupScheduleController;
use App\Http\Controllers\Api\V1\Auth\SysadminAuthController;
use App\Http\Controllers\Api\V1\Sysadmin\SystemConfigController;
use App\Http\Controllers\Api\V1\Sysadmin\SystemErrorLogController;
use App\Http\Controllers\Api\V1\Sysadmin\SystemHealthController;
use App\Http\Controllers\Api\V1\Sysadmin\SystemLogController;
use App\Http\Controllers\Api\V1\Sysadmin\SystemOperationsController;
use App\Http\Controllers\Api\V1\Sysadmin\SystemUserController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| System Operations Administrator Authentication (/api/v1/sysadmin/auth/*)
|--------------------------------------------------------------------------
| Strictly restricted to email & password for the dedicated `sysadmin` role.
*/
Route::prefix('auth')->name('auth.')->group(function (): void {
    Route::post('/login', [SysadminAuthController::class, 'login'])->middleware('throttle:login')->name('login');
    Route::post('/forgot-password', [SysadminAuthController::class, 'forgotPassword'])->middleware('throttle:forgot-password')->name('password.forgot');
    Route::post('/reset-password', [SysadminAuthController::class, 'resetPassword'])->middleware('throttle:password-reset')->name('password.reset');

    Route::middleware(['auth:sanctum', 'account.active', 'role.sysadmin:sysadmin', 'throttle:api'])->group(function (): void {
        Route::get('/me', [SysadminAuthController::class, 'me'])->name('me');
        Route::post('/change-password', [SysadminAuthController::class, 'changePassword'])->middleware('throttle:sensitive')->name('password.change');
        Route::post('/logout', [SysadminAuthController::class, 'logout'])->name('logout');
        Route::post('/tokens/revoke-all', [SysadminAuthController::class, 'revokeAll'])->name('tokens.revoke_all');
    });
});

/*
|--------------------------------------------------------------------------
| System Operations Administrator APIs (/api/v1/sysadmin/*)
|--------------------------------------------------------------------------
| Separate from business Admin (/api/v1/admin/*). Covers System Health,
| Centralized Logs, Masked Runtime/Env Config, Ops Actions, and DB Backups.
*/
Route::middleware(['auth:sanctum', 'account.active', 'role.sysadmin:sysadmin', 'throttle:api'])->group(function (): void {
    Route::get('/dashboard', [SystemHealthController::class, 'dashboard'])->name('dashboard');
    Route::get('/health', [SystemHealthController::class, 'index'])->name('health');

    Route::prefix('logs')->name('logs.')->group(function (): void {
        Route::get('/audit', [SystemLogController::class, 'audit'])->name('audit');
        Route::get('/email', [SystemLogController::class, 'email'])->name('email');
        Route::get('/backups', [SystemLogController::class, 'backups'])->name('backups');
        Route::get('/application', [SystemLogController::class, 'application'])->name('application');
    });

    Route::prefix('error-logs')->name('error_logs.')->group(function (): void {
        Route::get('/', [SystemErrorLogController::class, 'index'])->middleware('permission:system_logs.view')->name('index');
        Route::get('/{errorLog}', [SystemErrorLogController::class, 'show'])->middleware('permission:system_logs.view')->whereNumber('errorLog')->name('show');
        Route::delete('/{errorLog}', [SystemErrorLogController::class, 'destroy'])->middleware(['permission:system_logs.view', 'throttle:sensitive'])->whereNumber('errorLog')->name('destroy');
        Route::post('/clear', [SystemErrorLogController::class, 'clear'])->middleware(['permission:system_logs.view', 'throttle:sensitive'])->name('clear');
    });

    Route::prefix('users')->name('users.')->group(function (): void {
        Route::get('/', [SystemUserController::class, 'index'])->name('index');
        Route::get('/venues', [SystemUserController::class, 'venues'])->name('venues');
        Route::post('/', [SystemUserController::class, 'store'])->middleware('throttle:resource-creation')->name('store');
        Route::get('/{user}', [SystemUserController::class, 'show'])->whereNumber('user')->name('show');
        Route::patch('/{user}', [SystemUserController::class, 'update'])->whereNumber('user')->name('update');
        Route::patch('/{user}/status', [SystemUserController::class, 'updateStatus'])->middleware('throttle:sensitive')->whereNumber('user')->name('status');
        Route::delete('/{user}', [SystemUserController::class, 'destroy'])->middleware('throttle:sensitive')->whereNumber('user')->name('destroy');
    });

    Route::prefix('config')->name('config.')->group(function (): void {
        Route::get('/', [SystemConfigController::class, 'show'])->name('show');
        Route::patch('/', [SystemConfigController::class, 'update'])->middleware('throttle:sensitive')->name('update');
        Route::post('/reset', [SystemConfigController::class, 'reset'])->middleware('throttle:sensitive')->name('reset');
        Route::post('/test-email', [SystemConfigController::class, 'sendTestEmail'])->middleware('throttle:sensitive')->name('test_email');
        Route::get('/env-docker-template', [SystemConfigController::class, 'envDockerTemplate'])->name('env_docker_template');
    });

    Route::prefix('ops')->name('ops.')->group(function (): void {
        Route::post('/cache-clear', [SystemOperationsController::class, 'clearCache'])->middleware('throttle:sensitive')->name('cache_clear');
        Route::get('/failed-jobs', [SystemOperationsController::class, 'failedJobs'])->name('failed_jobs.index');
        Route::post('/failed-jobs/{id}/retry', [SystemOperationsController::class, 'retryFailedJob'])->middleware('throttle:sensitive')->name('failed_jobs.retry');
        Route::delete('/failed-jobs/{id}', [SystemOperationsController::class, 'forgetFailedJob'])->middleware('throttle:sensitive')->name('failed_jobs.forget');
        Route::post('/audit-logs/prune', [SystemOperationsController::class, 'pruneAuditLogs'])->middleware('throttle:sensitive')->name('audit_logs.prune');
        Route::post('/backups/weekly-report', [SystemOperationsController::class, 'sendWeeklyBackupReport'])->middleware('throttle:sensitive')->name('backups.weekly_report');
        Route::post('/backups/sweep', [SystemOperationsController::class, 'sweepOrphanedBackups'])->middleware('throttle:sensitive')->name('backups.sweep');
    });

    Route::prefix('database-backups')->name('database_backups.')->group(function (): void {
        Route::get('/', [DatabaseBackupController::class, 'index'])->middleware('permission:database_backups.view')->name('index');
        Route::post('/', [DatabaseBackupController::class, 'store'])->middleware(['permission:database_backups.create', 'throttle:resource-creation'])->name('store');
        Route::post('/upload', [DatabaseBackupController::class, 'upload'])->middleware(['permission:database_backups.create', 'throttle:resource-creation'])->name('upload');
        Route::post('/bulk-delete', [DatabaseBackupController::class, 'bulkDestroy'])->middleware(['permission:database_backups.delete', 'throttle:sensitive'])->name('bulk_destroy');
        Route::post('/restore-upload', [DatabaseBackupController::class, 'restoreUploaded'])->middleware(['permission:database_backups.create', 'permission:database_backups.restore', 'throttle:sensitive'])->name('restore_upload');
        Route::get('/monitoring', [DatabaseBackupController::class, 'monitoring'])->middleware('permission:database_backups.view')->name('monitoring');
        Route::get('/operations', [DatabaseBackupLogController::class, 'restores'])->middleware('permission:database_backups.view')->name('operations.index');
        Route::get('/operations/{restoreLog}', [DatabaseBackupLogController::class, 'showRestore'])->middleware('permission:database_backups.view')->whereNumber('restoreLog')->name('operations.show');
        Route::post('/operations/bulk-delete', [DatabaseBackupLogController::class, 'bulkDestroyRestores'])->middleware(['permission:database_backups.delete', 'throttle:sensitive'])->name('operations.bulk_destroy');
        Route::delete('/operations/{restoreLog}', [DatabaseBackupLogController::class, 'destroyRestore'])->middleware(['permission:database_backups.delete', 'throttle:sensitive'])->whereNumber('restoreLog')->name('operations.destroy');
        Route::get('/audit-logs', [DatabaseBackupLogController::class, 'auditLogs'])->middleware('permission:database_backups.view')->name('audit_logs');
        Route::get('/{backup}', [DatabaseBackupController::class, 'show'])->middleware('permission:database_backups.view')->whereNumber('backup')->name('show');
        Route::get('/{backup}/download', [DatabaseBackupController::class, 'download'])->middleware(['permission:database_backups.view', 'throttle:sensitive'])->whereNumber('backup')->name('download');
        Route::post('/{backup}/restore', [DatabaseBackupController::class, 'restore'])->middleware(['permission:database_backups.restore', 'throttle:sensitive'])->whereNumber('backup')->name('restore');
        Route::delete('/{backup}', [DatabaseBackupController::class, 'destroy'])->middleware('permission:database_backups.delete')->whereNumber('backup')->name('destroy');
    });

    Route::prefix('backup-schedules')->name('database_backups.schedules.')->group(function (): void {
        Route::get('/', [DatabaseBackupScheduleController::class, 'index'])->middleware('permission:database_backups.manage_schedule')->name('index');
        Route::patch('/{schedule}', [DatabaseBackupScheduleController::class, 'update'])->middleware('permission:database_backups.manage_schedule')->name('update');
        Route::post('/{schedule}/run', [DatabaseBackupScheduleController::class, 'run'])->middleware(['permission:database_backups.create', 'throttle:resource-creation'])->name('run');
    });
});
