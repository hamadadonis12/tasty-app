<?php

declare(strict_types=1);

use App\Http\Api\V1\Admin\NetworkAccessController as AdminNetworkAccessController;
use App\Http\Api\V1\AdminGate\AdminGateController;
use Illuminate\Support\Facades\Route;

/*
 * Who may use the admin console, by network address (docs/ops/admin-vpn.md).
 * Kept in its own file, loaded from api.php.
 */

/*
 * Asked by Caddy only, on the private network (HideInternalRoutesOnPublicHost
 * and Caddy hide them from the internet). Without the general per-address
 * limit: the check runs for every request an allowed person's browser makes
 * to the console. The two forms count their own tries.
 */
Route::prefix('admin-gate')->name('admin-gate.')->withoutMiddleware('throttle:api')->group(function (): void {
    Route::get('check', [AdminGateController::class, 'check'])->name('check');
    Route::post('request', [AdminGateController::class, 'ask'])->name('request');
    Route::get('confirm', [AdminGateController::class, 'showConfirm'])->name('confirm.show');
    Route::post('confirm', [AdminGateController::class, 'confirm'])->name('confirm');
});

// The console's Network access page.
Route::middleware(['auth:sanctum', 'active'])->prefix('admin')->name('admin.')
    ->middleware(['admin-network', 'admin-two-factor'])->group(function (): void {
        Route::get('network', [AdminNetworkAccessController::class, 'index'])->name('network.index');
        Route::get('network/waiting', [AdminNetworkAccessController::class, 'waiting'])->name('network.waiting');
        Route::middleware('throttle:account-actions')->group(function (): void {
            Route::post('network/allowances', [AdminNetworkAccessController::class, 'store'])
                ->middleware('idempotency')->name('network.allowances.store');
            Route::delete('network/allowances/{allowance}', [AdminNetworkAccessController::class, 'destroy'])
                ->whereUuid('allowance')->name('network.allowances.destroy');
            Route::post('network/requests/{accessRequest}/approve', [AdminNetworkAccessController::class, 'approve'])
                ->whereUuid('accessRequest')->middleware('idempotency')->name('network.requests.approve');
            Route::post('network/requests/{accessRequest}/deny', [AdminNetworkAccessController::class, 'deny'])
                ->whereUuid('accessRequest')->name('network.requests.deny');
        });
    });
