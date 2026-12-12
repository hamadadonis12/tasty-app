<?php

declare(strict_types=1);

use App\Http\Api\V1\Admin\DeliveryController as AdminDeliveryController;
use App\Http\Api\V1\Admin\LiveOperationsController as AdminLiveOperationsController;
use App\Http\Api\V1\Admin\MarketingController as AdminMarketingController;
use App\Http\Api\V1\Admin\VoucherController as AdminVoucherController;
use Illuminate\Support\Facades\Route;

/*
 * Advanced admin tools (tracker close-out): marketing campaigns, the live
 * operations map, live support chat, platform vouchers and the finance
 * overview. Kept in their own file, loaded from api.php, so the shared route
 * file changes by one line.
 */
Route::middleware(['auth:sanctum', 'active'])->group(function (): void {
    Route::prefix('admin')->name('admin.')->middleware(['admin-network', 'admin-two-factor'])->group(function (): void {
        // The live operations map: active orders, online drivers, late ones.
        Route::get('live-operations', AdminLiveOperationsController::class)->name('live-operations');
        // Give an order to a driver operations chose; the driver still accepts.
        Route::post('deliveries/{delivery}/offer-to-driver', [AdminDeliveryController::class, 'offerToDriver'])
            ->whereUuid('delivery')->middleware('idempotency')->name('deliveries.offer-to-driver');

        // Vouchers: codes with a budget, funding and eligibility; batches of single-use codes.
        Route::prefix('vouchers')->name('vouchers.')->group(function (): void {
            Route::get('/', [AdminVoucherController::class, 'index'])->name('index');
            Route::post('/', [AdminVoucherController::class, 'store'])->middleware('idempotency')->name('store');
            Route::get('batches', [AdminVoucherController::class, 'batches'])->name('batches.index');
            // A retried form must not make a second batch of codes.
            Route::post('batches', [AdminVoucherController::class, 'storeBatch'])->middleware(['throttle:account-actions', 'idempotency:required'])->name('batches.store');
            Route::get('batches/{batch}/codes', [AdminVoucherController::class, 'download'])->whereUuid('batch')->middleware('throttle:exports')->name('batches.download');
            Route::post('batches/{batch}/close', [AdminVoucherController::class, 'closeBatch'])->whereUuid('batch')->name('batches.close');
        });

        // Marketing: segments and campaigns.
        Route::prefix('marketing')->name('marketing.')->group(function (): void {
            Route::get('segments', [AdminMarketingController::class, 'segments'])->name('segments.index');
            Route::post('segments', [AdminMarketingController::class, 'storeSegment'])->name('segments.store');
            Route::patch('segments/{segment}', [AdminMarketingController::class, 'updateSegment'])->whereUuid('segment')->name('segments.update');
            Route::post('segments/{segment}/archive', [AdminMarketingController::class, 'archiveSegment'])->whereUuid('segment')->name('segments.archive');
            // The live count while rules are being chosen.
            Route::post('audience-preview', [AdminMarketingController::class, 'preview'])->middleware('throttle:60,1')->name('audience-preview');

            Route::get('campaigns', [AdminMarketingController::class, 'campaigns'])->name('campaigns.index');
            Route::post('campaigns', [AdminMarketingController::class, 'store'])->middleware('idempotency')->name('campaigns.store');
            Route::get('campaigns/{campaign}', [AdminMarketingController::class, 'show'])->whereUuid('campaign')->name('campaigns.show');
            Route::patch('campaigns/{campaign}', [AdminMarketingController::class, 'update'])->whereUuid('campaign')->name('campaigns.update');
            // A retried launch must not start a second sending.
            Route::post('campaigns/{campaign}/{action}', [AdminMarketingController::class, 'act'])
                ->whereUuid('campaign')->where('action', 'launch|pause|resume|cancel')
                ->middleware(['throttle:account-actions', 'idempotency'])->name('campaigns.act');
            Route::post('campaigns/{campaign}/test', [AdminMarketingController::class, 'test'])
                ->whereUuid('campaign')->middleware('throttle:account-actions')->name('campaigns.test');

            Route::get('test-recipients', [AdminMarketingController::class, 'testRecipients'])->name('test-recipients.index');
            Route::post('test-recipients', [AdminMarketingController::class, 'addTestRecipient'])->name('test-recipients.store');
            Route::delete('test-recipients/{recipient}', [AdminMarketingController::class, 'removeTestRecipient'])
                ->whereNumber('recipient')->name('test-recipients.destroy');
        });
    });
});
