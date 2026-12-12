<?php

declare(strict_types=1);

use App\Http\Api\V1\Admin\AppSettingsController as AdminAppSettingsController;
use App\Http\Api\V1\Admin\StatusPageController as AdminStatusPageController;
use App\Http\Api\V1\System\ClientConfigController;
use App\Http\Api\V1\System\StatusController;
use Illuminate\Support\Facades\Route;

/*
 * Remote settings for the apps and the public status page (enterprise gaps
 * A8; docs/ops/status-page.md). Kept in its own file, loaded from api.php.
 */

// Read by the apps at start, before anyone signs in.
Route::get('system/config', ClientConfigController::class)
    ->middleware('throttle:discovery')->name('system.config');

// Read by the status site (status.<domain>), through Caddy.
Route::get('system/status', [StatusController::class, 'show'])
    ->middleware('throttle:discovery')->name('system.status');

/*
 * Alertmanager's webhook. Under /admin so that it is only reachable on the
 * private network (Caddy and HideInternalRoutesOnPublicHost hide /admin from
 * the internet), and guarded by its own token rather than a signed-in
 * administrator.
 */
Route::post('admin/status-alerts', [StatusController::class, 'alerts'])
    ->withoutMiddleware('throttle:api')->name('admin.status-alerts');

Route::middleware(['auth:sanctum', 'active'])->prefix('admin')->name('admin.')
    ->middleware(['admin-network', 'admin-two-factor'])->group(function (): void {
        Route::get('app-settings', [AdminAppSettingsController::class, 'show'])->name('app-settings.show');
        Route::get('status-page', [AdminStatusPageController::class, 'show'])->name('status-page.show');

        Route::middleware('throttle:account-actions')->group(function (): void {
            Route::put('app-settings', [AdminAppSettingsController::class, 'update'])->name('app-settings.update');
            Route::put('status-page/components/{component}', [AdminStatusPageController::class, 'overrideComponent'])
                ->where('component', '[a-z_]{2,32}')->name('status-page.components.update');
            Route::post('status-page/incidents', [AdminStatusPageController::class, 'storeIncident'])
                ->middleware('idempotency')->name('status-page.incidents.store');
            Route::post('status-page/incidents/{incident}/updates', [AdminStatusPageController::class, 'storeUpdate'])
                ->whereUuid('incident')->middleware('idempotency')->name('status-page.incidents.updates.store');
        });
    });
