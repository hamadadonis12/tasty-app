<?php

declare(strict_types=1);

use App\Http\Api\V1\Admin\AdBannerController as AdminAdBannerController;
use App\Http\Api\V1\Admin\RestaurantImageController as AdminRestaurantImageController;
use App\Http\Api\V1\Customer\AdController as CustomerAdController;
use App\Http\Api\V1\Owner\RestaurantImageController as OwnerRestaurantImageController;
use Illuminate\Support\Facades\Route;

/*
 * Restaurant cover photos and logos, and promoted banners ("ads") in the
 * customer app (owner request, like HungerStation). Kept in their own file,
 * loaded from api.php.
 */

// The app's Home asks for banners like it asks for restaurants: open to guests.
Route::prefix('customer')->name('customer.')->group(function (): void {
    Route::get('ads', [CustomerAdController::class, 'index'])->middleware('throttle:discovery')->name('ads.index');
    // Seen and tapped, in batches; counted only.
    Route::post('ads/events', [CustomerAdController::class, 'events'])
        ->middleware(['throttle:ad-events', 'optional-customer'])->name('ads.events');
});

Route::middleware(['auth:sanctum', 'active'])->group(function (): void {
    Route::prefix('owner')->name('owner.')->group(function (): void {
        Route::get('restaurants/{restaurant}/images', [OwnerRestaurantImageController::class, 'show'])
            ->whereUuid('restaurant')->name('restaurants.images.show');
        Route::post('restaurants/{restaurant}/images/{kind}', [OwnerRestaurantImageController::class, 'store'])
            ->whereUuid('restaurant')->whereIn('kind', ['cover', 'logo'])->name('restaurants.images.store');
        Route::delete('restaurants/{restaurant}/images/{kind}', [OwnerRestaurantImageController::class, 'destroy'])
            ->whereUuid('restaurant')->whereIn('kind', ['cover', 'logo'])->name('restaurants.images.destroy');
        Route::post('branches/{branch}/cover', [OwnerRestaurantImageController::class, 'storeBranchCover'])
            ->where('branch', '[0-9a-fA-F-]{36}|all')->name('branches.cover.store');
        Route::delete('branches/{branch}/cover', [OwnerRestaurantImageController::class, 'destroyBranchCover'])
            ->where('branch', '[0-9a-fA-F-]{36}|all')->name('branches.cover.destroy');
    });

    Route::prefix('admin')->name('admin.')->middleware(['admin-network', 'admin-two-factor'])->group(function (): void {
        Route::get('restaurants/{restaurant}/images', [AdminRestaurantImageController::class, 'show'])
            ->whereUuid('restaurant')->name('restaurants.images.show');
        Route::post('restaurants/{restaurant}/images/{kind}', [AdminRestaurantImageController::class, 'store'])
            ->whereUuid('restaurant')->whereIn('kind', ['cover', 'logo'])->name('restaurants.images.store');
        Route::delete('restaurants/{restaurant}/images/{kind}', [AdminRestaurantImageController::class, 'destroy'])
            ->whereUuid('restaurant')->whereIn('kind', ['cover', 'logo'])->name('restaurants.images.destroy');
        Route::post('branches/{branch}/cover', [AdminRestaurantImageController::class, 'storeBranchCover'])
            ->whereUuid('branch')->name('branches.cover.store');
        Route::delete('branches/{branch}/cover', [AdminRestaurantImageController::class, 'destroyBranchCover'])
            ->whereUuid('branch')->name('branches.cover.destroy');

        Route::get('ads', [AdminAdBannerController::class, 'index'])->name('ads.index');
        Route::post('ads', [AdminAdBannerController::class, 'store'])->middleware('idempotency')->name('ads.store');
        Route::get('ads/dishes', [AdminAdBannerController::class, 'dishes'])->name('ads.dishes');
        Route::get('ads/{banner}', [AdminAdBannerController::class, 'show'])->whereUuid('banner')->name('ads.show');
        Route::patch('ads/{banner}', [AdminAdBannerController::class, 'update'])->whereUuid('banner')->name('ads.update');
        Route::post('ads/{banner}/image', [AdminAdBannerController::class, 'replaceImage'])->whereUuid('banner')->name('ads.image');
        Route::delete('ads/{banner}', [AdminAdBannerController::class, 'destroy'])->whereUuid('banner')->name('ads.destroy');
    });
});
