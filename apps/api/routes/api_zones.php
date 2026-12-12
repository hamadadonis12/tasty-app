<?php

declare(strict_types=1);

use App\Http\Api\V1\Admin\ZoneController as AdminZoneController;
use App\Http\Api\V1\Admin\ZonePreviewController as AdminZonePreviewController;
use Illuminate\Support\Facades\Route;

/*
 * The zone drawing tool (enterprise gaps A4): draw, preview, save and switch
 * on delivery zones per city. Kept in its own file, loaded from api.php.
 */
Route::middleware(['auth:sanctum', 'active'])->prefix('admin')->name('admin.')
    ->middleware(['admin-network', 'admin-two-factor'])->group(function (): void {
        Route::get('zones', [AdminZoneController::class, 'index'])->name('zones.index');
        Route::get('zones/export', [AdminZoneController::class, 'export'])->name('zones.export');
        Route::post('zones/preview', [AdminZonePreviewController::class, 'preview'])->name('zones.preview');
        Route::get('zones/{zone}', [AdminZoneController::class, 'show'])->whereUuid('zone')->name('zones.show');
        Route::get('zones/{zone}/impact', [AdminZonePreviewController::class, 'impact'])->whereUuid('zone')->name('zones.impact');

        Route::middleware('throttle:account-actions')->group(function (): void {
            Route::post('zones', [AdminZoneController::class, 'store'])->middleware('idempotency')->name('zones.store');
            Route::patch('zones/{zone}', [AdminZoneController::class, 'update'])->whereUuid('zone')->name('zones.update');
            Route::post('zones/{zone}/versions', [AdminZoneController::class, 'storeVersion'])
                ->whereUuid('zone')->middleware('idempotency')->name('zones.versions.store');
            Route::post('zones/{zone}/versions/{version}/activate', [AdminZoneController::class, 'activate'])
                ->whereUuid('zone')->whereUuid('version')->name('zones.versions.activate');
            Route::post('zones/{zone}/deactivate', [AdminZoneController::class, 'deactivate'])->whereUuid('zone')->name('zones.deactivate');
            Route::put('zones/{zone}/branches', [AdminZoneController::class, 'branches'])->whereUuid('zone')->name('zones.branches');
        });
    });
