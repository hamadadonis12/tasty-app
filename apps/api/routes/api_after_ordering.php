<?php

declare(strict_types=1);

use App\Http\Api\V1\Admin\ChatLogController as AdminChatLogController;
use App\Http\Api\V1\Admin\DisputeController as AdminDisputeController;
use App\Http\Api\V1\Chat\ChatController;
use App\Http\Api\V1\Public\DisputePhotoController;
use Illuminate\Support\Facades\Route;

/*
 * After ordering (HungerStation package 3). Kept in its own file, loaded
 * from api.php, so the shared route file changes by one line.
 *
 * Chat between an order's customer and its driver (docs/ops/order-chat.md):
 * the customer from their order, the driver from their delivery, behind the
 * order-chat switch and their own limits.
 */
Route::middleware(['auth:sanctum', 'active', 'feature:order-chat'])->group(function (): void {
    Route::prefix('customer/orders/{order}/chat')->whereUuid('order')->name('customer.orders.chat.')->group(function (): void {
        Route::get('/', [ChatController::class, 'customerShow'])->middleware('throttle:chat-read')->name('show');
        Route::post('/', [ChatController::class, 'customerSend'])->middleware('throttle:chat-send')->name('store');
        Route::post('read', [ChatController::class, 'customerRead'])->middleware('throttle:chat-read')->name('read');
        Route::post('typing', [ChatController::class, 'customerTyping'])->middleware('throttle:chat-read')->name('typing');
    });

    Route::prefix('driver/delivery/{delivery}/chat')->whereUuid('delivery')->middleware('driver')->name('driver.delivery.chat.')->group(function (): void {
        Route::get('/', [ChatController::class, 'driverShow'])->middleware('throttle:chat-read')->name('show');
        Route::post('/', [ChatController::class, 'driverSend'])->middleware('throttle:chat-send')->name('store');
        Route::post('read', [ChatController::class, 'driverRead'])->middleware('throttle:chat-read')->name('read');
        Route::post('typing', [ChatController::class, 'driverTyping'])->middleware('throttle:chat-read')->name('typing');
    });
});

Route::middleware(['auth:sanctum', 'active'])->group(function (): void {
    // The console: an order's chat, for support. Each reading is audited.
    Route::get('admin/orders/{order}/chat', [AdminChatLogController::class, 'forOrder'])
        ->whereUuid('order')->middleware(['admin-network', 'admin-two-factor'])->name('admin.orders.chat');
});

/*
 * Help from the order (docs/ops/order-help.md): a photo the customer sent,
 * behind a signed link that works for a few minutes; and, for support, the
 * photos (each view audited) and the automatic resolution rules.
 */
Route::get('files/dispute-photos/{photo}', DisputePhotoController::class)
    ->whereUuid('photo')->middleware(['signed:relative', 'throttle:discovery'])->name('files.dispute-photo');

Route::middleware(['auth:sanctum', 'active'])->prefix('admin')->name('admin.')
    ->middleware(['admin-network', 'admin-two-factor'])->group(function (): void {
        Route::get('disputes/{dispute}/photos/{photo}', [AdminDisputeController::class, 'photo'])
            ->whereUuid('dispute')->whereUuid('photo')->name('disputes.photos.show');
        Route::get('support/auto-resolution', [AdminDisputeController::class, 'autoResolution'])->name('support.auto-resolution.show');
        Route::put('support/auto-resolution', [AdminDisputeController::class, 'updateAutoResolution'])->name('support.auto-resolution.update');
    });
