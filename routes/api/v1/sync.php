<?php

use App\Http\Controllers\Api\V1\OfflineHoldController;
use App\Http\Controllers\Api\V1\SyncController;
use App\Http\Middleware\EnsureSyncEnabled;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Offline-First Synchronization API (/api/v1/sync/*)
|--------------------------------------------------------------------------
|
| Protected by Sanctum auth, active account verification, dedicated sync
| rate limiting, and the COURTFLEX_SYNC_ENABLED production kill switch.
|
*/

Route::middleware(['auth:sanctum', 'account.active', 'throttle:sync', EnsureSyncEnabled::class])
    ->group(function (): void {
        Route::get('/status', [SyncController::class, 'status'])->name('status');
        Route::get('/bootstrap', [SyncController::class, 'bootstrap'])->name('bootstrap');
        Route::post('/devices/register', [SyncController::class, 'registerDevice'])->name('devices.register');
        Route::post('/push', [SyncController::class, 'push'])->name('push');
        Route::post('/pull', [SyncController::class, 'pull'])->name('pull');
        Route::post('/batch', [SyncController::class, 'batch'])->name('batch');
        Route::post('/uploads', [SyncController::class, 'upload'])->name('uploads.store');
        // One device runs an event offline; see OfflineHoldService.
        Route::get('/holds', [OfflineHoldController::class, 'show'])->name('holds.show');
        Route::post('/holds', [OfflineHoldController::class, 'store'])->name('holds.store');
        Route::delete('/holds', [OfflineHoldController::class, 'destroy'])->name('holds.destroy');
        Route::get('/conflicts', [SyncController::class, 'conflicts'])->name('conflicts.index');
        Route::post('/conflicts/{conflict}/resolve', [SyncController::class, 'resolveConflict'])->name('conflicts.resolve');
        Route::get('/history', [SyncController::class, 'history'])->name('history');
        Route::post('/retry', [SyncController::class, 'retry'])->name('retry');
    });
