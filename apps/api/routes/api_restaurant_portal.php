<?php

declare(strict_types=1);

use App\Http\Api\V1\Admin\OfferReviewController as AdminOfferReviewController;
use App\Http\Api\V1\Customer\DealsController as CustomerDealsController;
use App\Http\Api\V1\Customer\ReviewController as CustomerReviewController;
use App\Http\Api\V1\Owner\MenuBulkController as OwnerMenuBulkController;
use App\Http\Api\V1\Owner\OfferController as OwnerOfferController;
use App\Http\Api\V1\Owner\ReportController as OwnerReportController;
use App\Http\Api\V1\Owner\ReviewController as OwnerReviewController;
use App\Http\Api\V1\Owner\SearchController as OwnerSearchController;
use Illuminate\Support\Facades\Route;

/*
 * The restaurant portal's advanced pages: offers the restaurant runs itself,
 * sales reports as a spreadsheet, answering and reporting reviews, and
 * editing many dishes at once. Kept in their own file, loaded from api.php.
 */

// Open to guests, like the rest of browsing.
Route::prefix('customer')->name('customer.')->middleware('throttle:discovery')->group(function (): void {
    Route::get('deals', [CustomerDealsController::class, 'index'])->name('deals.index');
    Route::get('restaurants/{restaurant}/reviews', [CustomerReviewController::class, 'index'])
        ->whereUuid('restaurant')->name('restaurants.reviews');
});

Route::middleware(['auth:sanctum', 'active'])->group(function (): void {
    Route::prefix('owner')->name('owner.')->group(function (): void {
        Route::get('branches/{branch}/offers', [OwnerOfferController::class, 'index'])->whereUuid('branch')->name('offers.index');
        Route::post('branches/{branch}/offers/preview', [OwnerOfferController::class, 'preview'])->whereUuid('branch')->name('offers.preview');
        Route::post('branches/{branch}/offers', [OwnerOfferController::class, 'store'])
            ->whereUuid('branch')->middleware('idempotency')->name('offers.store');
        Route::patch('branches/{branch}/offers/{offer}', [OwnerOfferController::class, 'update'])
            ->whereUuid('branch')->whereUuid('offer')->name('offers.update');
        Route::post('branches/{branch}/offers/{offer}/state', [OwnerOfferController::class, 'state'])
            ->whereUuid('branch')->whereUuid('offer')->middleware('idempotency')->name('offers.state');

        Route::get('branches/{branch}/reports/export', [OwnerReportController::class, 'export'])->middleware(['read-replica', 'throttle:exports'])
            ->where('branch', '[0-9a-fA-F-]{36}|all')->name('branches.reports.export');

        // The top bar's search: orders and dishes (portal redesign).
        Route::get('branches/{branch}/search', OwnerSearchController::class)->where('branch', '[0-9a-fA-F-]{36}|all')->middleware('throttle:60,1')->name('branches.search');

        Route::get('branches/{branch}/reviews', [OwnerReviewController::class, 'index'])
            ->where('branch', '[0-9a-fA-F-]{36}|all')->name('reviews.index');
        Route::put('branches/{branch}/reviews/{rating}/reply', [OwnerReviewController::class, 'reply'])
            ->whereUuid('branch')->whereUuid('rating')->middleware('throttle:account-actions')->name('reviews.reply');
        Route::delete('branches/{branch}/reviews/{rating}/reply', [OwnerReviewController::class, 'removeReply'])
            ->whereUuid('branch')->whereUuid('rating')->name('reviews.reply.destroy');
        Route::post('branches/{branch}/reviews/{rating}/report', [OwnerReviewController::class, 'report'])
            ->whereUuid('branch')->whereUuid('rating')->middleware('throttle:account-actions')->name('reviews.report');

        Route::patch('branches/{branch}/menu/bulk', [OwnerMenuBulkController::class, 'update'])
            ->whereUuid('branch')->middleware('idempotency')->name('menu.bulk');
        Route::post('branches/{branch}/menu/import', [OwnerMenuBulkController::class, 'import'])
            ->whereUuid('branch')->middleware('idempotency')->name('menu.import');
        Route::get('branches/{branch}/menu/export', [OwnerMenuBulkController::class, 'export'])
            ->whereUuid('branch')->name('menu.export');
    });

    Route::prefix('admin')->name('admin.')->middleware(['admin-network', 'admin-two-factor'])->group(function (): void {
        Route::get('offers', [AdminOfferReviewController::class, 'index'])->name('offers.index');
        Route::get('offers/settings', [AdminOfferReviewController::class, 'settings'])->name('offers.settings');
        Route::put('offers/settings', [AdminOfferReviewController::class, 'updateSettings'])->name('offers.settings.update');
        Route::post('offers/{offer}/review', [AdminOfferReviewController::class, 'review'])
            ->whereUuid('offer')->middleware('idempotency')->name('offers.review');
    });
});
