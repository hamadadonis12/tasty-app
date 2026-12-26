<?php

declare(strict_types=1);

use App\Http\Api\V1\Admin\FinanceController as AdminFinanceController;
use App\Http\Api\V1\Driver\DriverCashController;
use App\Http\Api\V1\Driver\DriverDemandController;
use App\Http\Api\V1\Driver\DriverShiftController;
use App\Http\Api\V1\Public\DriverPhotoController;
use Illuminate\Support\Facades\Route;

/*
 * Driver cash limit, demand map and the driver's own figures (enterprise
 * gaps B2). Kept in its own file, loaded from api.php.
 */

/*
 * The driver's profile photo, by a short-lived signed link only. The link is
 * the permission: it is handed out on the driver's own profile
 * (GET /driver/profile, photo_url).
 */
Route::get('files/driver-photos/{document}', DriverPhotoController::class)
    ->whereUuid('document')->middleware(['signed:relative', 'throttle:discovery'])->name('files.driver-photo');

Route::middleware(['auth:sanctum', 'active'])->group(function (): void {
    // The driver's own record only, as every driver route (`driver` middleware).
    Route::prefix('driver')->name('driver.')->middleware('driver')->group(function (): void {
        // Cash held against the city's limit, and where to hand it in.
        Route::get('cash', [DriverCashController::class, 'show'])->name('cash.show');
        // Busy areas of the driver's city, refreshed every few minutes.
        Route::get('demand', [DriverDemandController::class, 'show'])->name('demand.show');
        // The shifts the driver's fleet booked: now and the next seven days.
        Route::get('shifts', [DriverShiftController::class, 'index'])->name('shifts.index');
        // Ask the company to swap a shift or for a day off; take it back while unanswered.
        Route::post('shift-requests', [DriverShiftController::class, 'ask'])->middleware('throttle:account-actions')->name('shift-requests.store');
        Route::post('shift-requests/{shiftRequest}/withdraw', [DriverShiftController::class, 'withdraw'])->whereUuid('shiftRequest')->name('shift-requests.withdraw');
    });

    Route::prefix('admin')->name('admin.')->middleware(['admin-network', 'admin-two-factor'])->group(function (): void {
        // Drivers over their city's cash limit, or close to it (finance).
        Route::get('drivers/cash-limits', [AdminFinanceController::class, 'cashOverLimit'])->name('drivers.cash-limits');
        Route::get('drivers/cash-held', [AdminFinanceController::class, 'cashHeld'])->name('drivers.cash-held');
    });
});
