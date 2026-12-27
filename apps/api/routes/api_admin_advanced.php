<?php

declare(strict_types=1);

use App\Http\Api\V1\Admin\DeliveryController as AdminDeliveryController;
use App\Http\Api\V1\Admin\FinanceBoardController;
use App\Http\Api\V1\Admin\FinanceOverviewController as AdminFinanceOverviewController;
use App\Http\Api\V1\Admin\GrowthBoardController;
use App\Http\Api\V1\Admin\LiveExtrasController;
use App\Http\Api\V1\Admin\LiveOperationsController as AdminLiveOperationsController;
use App\Http\Api\V1\Admin\MarketingController as AdminMarketingController;
use App\Http\Api\V1\Admin\OrderCancelController as AdminOrderCancelController;
use App\Http\Api\V1\Admin\PlatformBoardController;
use App\Http\Api\V1\Admin\PushHealthController as AdminPushHealthController;
use App\Http\Api\V1\Admin\RefundsController;
use App\Http\Api\V1\Admin\SupportChatController as AdminSupportChatController;
use App\Http\Api\V1\Admin\SupportInboxController;
use App\Http\Api\V1\Admin\SupportRefundController as AdminSupportRefundController;
use App\Http\Api\V1\Admin\VoucherController as AdminVoucherController;
use App\Http\Api\V1\Customer\SupportChatController as CustomerSupportChatController;
use Illuminate\Support\Facades\Route;

/*
 * Advanced admin tools (tracker close-out): marketing campaigns, the live
 * operations map, live support chat, platform vouchers and the finance
 * overview. Kept in their own file, loaded from api.php, so the shared route
 * file changes by one line.
 */
Route::middleware(['auth:sanctum', 'active'])->group(function (): void {
    // Live chat with support, from the customer app.
    Route::prefix('customer')->name('customer.')->group(function (): void {
        Route::get('support/chat', [CustomerSupportChatController::class, 'show'])->name('support.chat.show');
        Route::post('support/chat/messages', [CustomerSupportChatController::class, 'write'])
            ->middleware('throttle:30,1')->name('support.chat.write');
    });

    Route::prefix('admin')->name('admin.')->middleware(['admin-network', 'admin-two-factor'])->group(function (): void {
        // The live operations map: active orders, online drivers, late ones.
        Route::get('live-operations', AdminLiveOperationsController::class)->name('live-operations');
        // Beside the live map: nearest drivers, delivery companies, pickup wait, busy fee (portal redesign).
        Route::get('live-operations/extras', LiveExtrasController::class)->name('live-operations.extras');
        // Give an order to a driver operations chose; the driver still accepts.
        Route::post('deliveries/{delivery}/offer-to-driver', [AdminDeliveryController::class, 'offerToDriver'])
            ->whereUuid('delivery')->middleware('idempotency')->name('deliveries.offer-to-driver');

        // Finance overview: money in and out, commission, payouts, driver cash.
        Route::get('finance/overview', [AdminFinanceOverviewController::class, 'show'])->middleware('read-replica')->name('finance.overview');
        Route::get('finance/board', FinanceBoardController::class)->middleware('read-replica')->name('finance.board');
        Route::get('growth/board', GrowthBoardController::class)->middleware('read-replica')->name('growth.board');
        Route::get('platform/board', PlatformBoardController::class)->name('platform.board');
        Route::put('platform/rules', [PlatformBoardController::class, 'rules'])->middleware('throttle:account-actions')->name('platform.rules');
        Route::get('finance/overview.csv', [AdminFinanceOverviewController::class, 'download'])->middleware(['read-replica', 'throttle:exports'])->name('finance.overview.download');

        // Live support chat: the queue, answering, ready answers.
        // One inbox for chats and cases (portal redesign).
        Route::get('support/inbox', SupportInboxController::class)->name('support.inbox');
        Route::prefix('support/chats')->name('support.chats.')->group(function (): void {
            Route::get('/', [AdminSupportChatController::class, 'index'])->name('index');
            Route::post('start', [AdminSupportChatController::class, 'start'])->middleware('throttle:account-actions')->name('start');
            Route::get('{chat}', [AdminSupportChatController::class, 'show'])->whereUuid('chat')->name('show');
            Route::post('{chat}/assign', [AdminSupportChatController::class, 'assign'])->whereUuid('chat')->name('assign');
            Route::post('{chat}/messages', [AdminSupportChatController::class, 'reply'])->whereUuid('chat')->name('reply');
            Route::post('{chat}/close', [AdminSupportChatController::class, 'close'])->whereUuid('chat')->name('close');
        });
        Route::get('support/canned-replies', [AdminSupportChatController::class, 'cannedReplies'])->name('support.canned-replies.index');
        Route::post('support/canned-replies', [AdminSupportChatController::class, 'storeCannedReply'])->name('support.canned-replies.store');
        Route::patch('support/canned-replies/{reply}', [AdminSupportChatController::class, 'updateCannedReply'])->whereUuid('reply')->name('support.canned-replies.update');
        // Cancel and refund from the order page, with who pays (portal redesign).
        Route::post('orders/{order}/cancel', [AdminOrderCancelController::class, 'store'])
            ->whereUuid('order')->middleware(['throttle:account-actions', 'idempotency:required'])->name('orders.cancel');
        // Every refund in one list (the Refunds page of the portal redesign).
        Route::get('refunds', RefundsController::class)->name('refunds.index');
        Route::get('refunds.csv', RefundsController::class)->middleware('throttle:exports')->name('refunds.download');
        // Cancels above the limit, waiting for a second administrator (the Refunds page).
        Route::get('cancel-requests', [AdminOrderCancelController::class, 'requests'])->name('cancel-requests.index');
        Route::post('cancel-requests/{cancelRequest}/approve', [AdminOrderCancelController::class, 'approve'])
            ->whereUuid('cancelRequest')->middleware(['throttle:account-actions', 'idempotency:required'])->name('cancel-requests.approve');
        Route::post('cancel-requests/{cancelRequest}/reject', [AdminOrderCancelController::class, 'reject'])
            ->whereUuid('cancelRequest')->middleware(['throttle:account-actions'])->name('cancel-requests.reject');
        // Give an order's payment back from a chat, within the support limit.
        Route::post('orders/{order}/support-refund', [AdminSupportRefundController::class, 'store'])
            ->whereUuid('order')->middleware(['throttle:account-actions', 'idempotency:required'])->name('orders.support-refund');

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

        // Push health: is the push service running and set up, phones with a token, last results, a test.
        Route::get('push-health', [AdminPushHealthController::class, 'show'])->name('push-health.show');
        Route::post('push-health/test', [AdminPushHealthController::class, 'test'])->middleware('throttle:account-actions')->name('push-health.test');
        Route::get('push-health/test/{notification}', [AdminPushHealthController::class, 'testResults'])->whereUuid('notification')->name('push-health.test.results');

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

            // Ready-made campaigns (cart left, first order, gone quiet, birthday, lunchtime), added as drafts.
            Route::get('templates', [AdminMarketingController::class, 'templates'])->name('templates.index');
            Route::post('templates/{template}', [AdminMarketingController::class, 'addTemplate'])
                ->where('template', '[a-z_]+')->middleware('idempotency')->name('templates.store');

            Route::get('test-recipients', [AdminMarketingController::class, 'testRecipients'])->name('test-recipients.index');
            Route::post('test-recipients', [AdminMarketingController::class, 'addTestRecipient'])->name('test-recipients.store');
            Route::delete('test-recipients/{recipient}', [AdminMarketingController::class, 'removeTestRecipient'])
                ->whereNumber('recipient')->name('test-recipients.destroy');
        });
    });
});
