<?php

declare(strict_types=1);

use App\Http\Api\V1\Admin\LoyaltyProgrammeController as AdminLoyaltyProgrammeController;
use App\Http\Api\V1\Admin\PlusController as AdminPlusController;
use App\Http\Api\V1\Customer\LoyaltyController as CustomerLoyaltyController;
use App\Http\Api\V1\Customer\MealDealsController as CustomerMealDealsController;
use App\Http\Api\V1\Customer\PlusController as CustomerPlusController;
use Illuminate\Support\Facades\Route;

/*
 * TastyLife Plus, the points rules and the Offer zone's meal deals
 * (docs/ops/tastylife-plus.md). Kept in its own file, loaded from api.php,
 * so the shared route file changes by one line.
 */

// Meal deals near the customer, for the Offer zone: open to guests like the
// rest of browsing (the app hides the Offer zone from guests itself).
Route::prefix('customer')->name('customer.')->middleware('throttle:discovery')->group(function (): void {
    Route::get('meal-deals', [CustomerMealDealsController::class, 'index'])->name('meal-deals.index');
});

Route::middleware(['auth:sanctum', 'active'])->group(function (): void {
    Route::prefix('customer')->name('customer.')->group(function (): void {
        Route::get('plus', [CustomerPlusController::class, 'show'])->name('plus.show');
        // A retried join without a key could prompt the phone twice.
        Route::post('plus/join', [CustomerPlusController::class, 'join'])
            ->middleware(['throttle:account-actions', 'idempotency:required'])->name('plus.join');
        Route::post('plus/trial', [CustomerPlusController::class, 'trial'])
            ->middleware('throttle:account-actions')->name('plus.trial');
        Route::post('plus/cancel', [CustomerPlusController::class, 'cancel'])
            ->middleware('throttle:account-actions')->name('plus.cancel');
        // A free-delivery voucher bought with points.
        Route::post('loyalty/vouchers', [CustomerLoyaltyController::class, 'buyVoucher'])
            ->middleware(['throttle:account-actions', 'idempotency:required'])->name('loyalty.vouchers.store');
    });

    Route::prefix('admin')->name('admin.')->middleware(['admin-network', 'admin-two-factor'])->group(function (): void {
        Route::get('loyalty-programme', [AdminLoyaltyProgrammeController::class, 'show'])->name('loyalty-programme.show');
        Route::patch('loyalty-programme', [AdminLoyaltyProgrammeController::class, 'update'])->name('loyalty-programme.update');

        Route::get('plus/plans', [AdminPlusController::class, 'plans'])->name('plus.plans.index');
        Route::post('plus/plans', [AdminPlusController::class, 'storePlan'])->middleware('idempotency')->name('plus.plans.store');
        Route::patch('plus/plans/{plan}', [AdminPlusController::class, 'updatePlan'])->whereUuid('plan')->name('plus.plans.update');
        Route::get('plus/settings', [AdminPlusController::class, 'settings'])->name('plus.settings.show');
        Route::patch('plus/settings', [AdminPlusController::class, 'updateSettings'])->name('plus.settings.update');
        Route::get('plus/subscribers', [AdminPlusController::class, 'subscribers'])->name('plus.subscribers.index');
        Route::post('plus/subscribers', [AdminPlusController::class, 'grant'])->middleware('idempotency:required')->name('plus.subscribers.grant');
        Route::post('plus/subscriptions/{subscription}/extend', [AdminPlusController::class, 'extend'])
            ->whereUuid('subscription')->middleware('idempotency')->name('plus.subscriptions.extend');
        Route::post('plus/subscriptions/{subscription}/cancel', [AdminPlusController::class, 'cancel'])
            ->whereUuid('subscription')->middleware('idempotency')->name('plus.subscriptions.cancel');
    });
});
