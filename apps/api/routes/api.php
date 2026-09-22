<?php

declare(strict_types=1);

use App\Http\Api\V1\Auth\LoginController;
use App\Http\Api\V1\Driver\DriverDeliveryController;
use App\Http\Api\V1\Driver\DriverEarningsController;
use App\Http\Api\V1\Driver\DriverOfferController;
use App\Http\Api\V1\Driver\DriverProfileController;
use App\Http\Api\V1\Owner\RestaurantController as OwnerRestaurantController;
use App\Http\Api\V1\System\HealthController;
use Illuminate\Support\Facades\Route;

/*
 * /api/v1
 *
 * Every route is either public and rate-limited, or behind auth:sanctum plus
 * `active`, which rejects a suspended account on each request rather than only
 * at login. Authorization beyond that is a policy or a scoped query inside the
 * controller - never a hidden button.
 */

Route::get('health', HealthController::class)->name('health');

Route::post('auth/login', [LoginController::class, 'store'])
    ->middleware('throttle:login')
    ->name('auth.login');

Route::middleware(['auth:sanctum', 'active'])->group(function (): void {
    Route::post('auth/logout', [LoginController::class, 'destroy'])->name('auth.logout');
    Route::get('auth/me', [LoginController::class, 'me'])->name('auth.me');

    /*
     * Driver.
     *
     * Every route here works from the authenticated user's own driver record,
     * bound by the `driver` middleware. None of them accepts a driver id, so
     * there is no endpoint through which one driver could act as another.
     *
     * Note what is absent: nothing creates an offer or assigns a delivery. A
     * driver can only answer what dispatch has already decided.
     */
    Route::prefix('driver')->name('driver.')->middleware('driver')->group(function (): void {
        Route::get('profile', [DriverProfileController::class, 'show'])->name('profile');
        Route::post('availability', [DriverProfileController::class, 'availability'])->name('availability');
        Route::post('location', [DriverProfileController::class, 'location'])
            ->middleware('throttle:location')->name('location');

        Route::get('offers', [DriverOfferController::class, 'index'])->name('offers.index');

        /*
         * whereUuid on every identifier.
         *
         * Without it a malformed id reaches the database and PostgreSQL
         * rejects it as invalid uuid syntax - which is a 500 carrying the SQL
         * rather than a clean 404, and a way to probe the shape of the schema.
         */
        Route::post('offers/{offer}/accept', [DriverOfferController::class, 'accept'])
            ->whereUuid('offer')->middleware('idempotency')->name('offers.accept');
        Route::post('offers/{offer}/decline', [DriverOfferController::class, 'decline'])
            ->whereUuid('offer')->middleware('idempotency')->name('offers.decline');

        Route::get('delivery/current', [DriverDeliveryController::class, 'current'])->name('delivery.current');
        Route::post('delivery/{delivery}/advance', [DriverDeliveryController::class, 'advance'])
            ->whereUuid('delivery')->middleware('idempotency')->name('delivery.advance');

        /*
         * Handover verification is deliberately not idempotency-wrapped.
         *
         * A replayed successful response would be harmless, but a replayed
         * *failed* one would not count against the attempt limit - which would
         * turn the limit into a formality for anyone guessing codes. The
         * domain service is already idempotent on success.
         */
        Route::post('delivery/{delivery}/handover', [DriverDeliveryController::class, 'handover'])
            ->whereUuid('delivery')->middleware('throttle:handover')->name('delivery.handover');

        Route::get('earnings', [DriverEarningsController::class, 'index'])->name('earnings');
        Route::get('deliveries', [DriverEarningsController::class, 'history'])->name('deliveries');
    });

    /*
     * Restaurant Owner.
     */
    Route::prefix('owner')->name('owner.')->group(function (): void {
        Route::get('restaurants', [OwnerRestaurantController::class, 'index'])->name('restaurants.index');
        Route::get('branches/{branch}', [OwnerRestaurantController::class, 'showBranch'])
            ->whereUuid('branch')->name('branches.show');
    });
});
