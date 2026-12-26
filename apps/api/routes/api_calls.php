<?php

declare(strict_types=1);

use App\Http\Api\V1\Admin\CallLogController as AdminCallLogController;
use App\Http\Api\V1\Calls\CallController;
use Illuminate\Support\Facades\Route;

/*
 * In-app calls between an order's customer and its driver
 * (docs/ops/in-app-calls.md). Kept in its own file, loaded from api.php.
 *
 * Starting a call: the customer from their order, the driver from their
 * delivery, each behind the in-app-calls switch and its own limit. After
 * that both use /calls/{call}, which answers only the call's two people.
 * The switch does not cover those, so a call under way can always finish.
 */
Route::middleware(['auth:sanctum', 'active'])->group(function (): void {
    Route::post('customer/orders/{order}/calls', [CallController::class, 'startForOrder'])
        ->whereUuid('order')->middleware(['feature:in-app-calls', 'throttle:calls-start'])->name('customer.orders.calls.store');

    Route::post('driver/delivery/{delivery}/calls', [CallController::class, 'startForDelivery'])
        ->whereUuid('delivery')->middleware(['driver', 'feature:in-app-calls', 'throttle:calls-start'])->name('driver.delivery.calls.store');

    // The restaurant (owner request, Dec 2026): the branch calls the order's
    // driver or customer; the driver calls the branch. The customer never
    // calls the restaurant.
    Route::post('owner/orders/{order}/calls/{who}', [CallController::class, 'startFromRestaurant'])
        ->whereUuid('order')->whereIn('who', ['driver', 'customer'])
        ->middleware(['feature:in-app-calls', 'throttle:calls-start'])->name('owner.orders.calls.store');
    Route::post('driver/delivery/{delivery}/calls/restaurant', [CallController::class, 'callRestaurant'])
        ->whereUuid('delivery')->middleware(['driver', 'feature:in-app-calls', 'throttle:calls-start'])->name('driver.delivery.calls.restaurant');

    Route::get('calls/current', [CallController::class, 'current'])
        ->middleware('throttle:calls-signal')->name('calls.current');

    Route::prefix('calls/{call}')->whereUuid('call')->name('calls.')->middleware('throttle:calls-signal')->group(function (): void {
        Route::get('/', [CallController::class, 'show'])->name('show');
        Route::post('accept', [CallController::class, 'accept'])->name('accept');
        Route::post('decline', [CallController::class, 'decline'])->name('decline');
        Route::post('end', [CallController::class, 'end'])->name('end');
        Route::get('signals', [CallController::class, 'signals'])->name('signals.index');
        Route::post('signals', [CallController::class, 'sendSignals'])->name('signals.store');
    });

    // The console: an order's calls (who called whom, when, how long).
    Route::get('admin/orders/{order}/calls', [AdminCallLogController::class, 'forOrder'])
        ->whereUuid('order')->middleware(['admin-network', 'admin-two-factor'])->name('admin.orders.calls');
});
