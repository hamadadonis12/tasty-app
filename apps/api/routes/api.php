<?php

declare(strict_types=1);

use App\Http\Api\V1\Auth\LoginController;
use App\Http\Api\V1\Owner\RestaurantController as OwnerRestaurantController;
use Illuminate\Support\Facades\Route;

/*
 * /api/v1
 *
 * Every route is either public and rate-limited, or behind auth:sanctum plus
 * the `active` middleware that rejects suspended accounts. Authorization
 * beyond that is a policy check inside the controller - never a hidden button.
 */

Route::post('auth/login', [LoginController::class, 'store'])
    ->middleware('throttle:login')
    ->name('auth.login');

Route::middleware(['auth:sanctum', 'active'])->group(function (): void {
    Route::post('auth/logout', [LoginController::class, 'destroy'])->name('auth.logout');
    Route::get('auth/me', [LoginController::class, 'me'])->name('auth.me');

    Route::prefix('owner')->name('owner.')->group(function (): void {
        Route::get('restaurants', [OwnerRestaurantController::class, 'index'])->name('restaurants.index');
        Route::get('branches/{branch}', [OwnerRestaurantController::class, 'showBranch'])->name('branches.show');
    });
});
