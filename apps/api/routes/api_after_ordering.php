<?php

declare(strict_types=1);

use App\Http\Api\V1\Admin\ChatLogController as AdminChatLogController;
use App\Http\Api\V1\Admin\DisputeController as AdminDisputeController;
use App\Http\Api\V1\Chat\ChatController;
use App\Http\Api\V1\Chat\RestaurantChatController;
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

    // The restaurant's messages with the driver and the customer (RestaurantChat).
    Route::prefix('owner/orders/{order}/chat/{thread}')->whereUuid('order')->whereIn('thread', ['driver', 'customer'])->name('owner.orders.chat.')->group(function (): void {
        Route::get('/', [RestaurantChatController::class, 'ownerShow'])->middleware('throttle:chat-read')->name('show');
        Route::post('/', [RestaurantChatController::class, 'ownerSend'])->middleware('throttle:chat-send')->name('store');
        Route::post('read', [RestaurantChatController::class, 'ownerRead'])->middleware('throttle:chat-read')->name('read');
    });
    Route::prefix('driver/delivery/{delivery}/restaurant-chat')->whereUuid('delivery')->middleware('driver')->name('driver.delivery.restaurant-chat.')->group(function (): void {
        Route::get('/', [RestaurantChatController::class, 'driverShow'])->middleware('throttle:chat-read')->name('show');
        Route::post('/', [RestaurantChatController::class, 'driverSend'])->middleware('throttle:chat-send')->name('store');
        Route::post('read', [RestaurantChatController::class, 'driverRead'])->middleware('throttle:chat-read')->name('read');
    });
    // The customer answers the restaurant; it never writes first (checked by RestaurantChat).
    Route::prefix('customer/orders/{order}/restaurant-chat')->whereUuid('order')->name('customer.orders.restaurant-chat.')->group(function (): void {
        Route::get('/', [RestaurantChatController::class, 'customerShow'])->middleware('throttle:chat-read')->name('show');
        Route::post('/', [RestaurantChatController::class, 'customerSend'])->middleware('throttle:chat-send')->name('store');
        Route::post('read', [RestaurantChatController::class, 'customerRead'])->middleware('throttle:chat-read')->name('read');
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
 * Help from the order (docs/ops/order-help.md): for support, the automatic
 * resolution rules. The photos' own routes (the customer's signed link and
 * the console's audited view) are with the other dispute routes.
 */
Route::middleware(['auth:sanctum', 'active', 'admin-network', 'admin-two-factor'])
    ->prefix('admin')->name('admin.')->group(function (): void {
        Route::get('support/auto-resolution', [AdminDisputeController::class, 'autoResolution'])->name('support.auto-resolution.show');
        Route::put('support/auto-resolution', [AdminDisputeController::class, 'updateAutoResolution'])->name('support.auto-resolution.update');
    });
