<?php

declare(strict_types=1);

use App\Http\Api\V1\Admin\WalletController as AdminWalletController;
use App\Http\Api\V1\Customer\WalletController as CustomerWalletController;
use App\Http\Api\V1\Payments\CardWebhookController;
use Illuminate\Support\Facades\Route;

/*
 * The customer wallet (docs/ops/wallet.md). Kept in its own file, loaded
 * from api.php. Every switch is off until finance turns it on; the customer
 * endpoints then answer WALLET_UNAVAILABLE.
 */

// The card provider's callback after a card was saved on its page.
Route::post('payments/card-webhooks/{provider}', CardWebhookController::class)
    ->where('provider', '[a-z_]+')->middleware('throttle:payment-webhooks')->name('payments.card-webhook');

Route::middleware(['auth:sanctum', 'active'])->group(function (): void {
    Route::prefix('customer/wallet')->name('customer.wallet.')->group(function (): void {
        Route::get('/', [CustomerWalletController::class, 'show'])->name('show');
        Route::get('history', [CustomerWalletController::class, 'history'])->name('history');

        Route::post('top-ups', [CustomerWalletController::class, 'topUp'])
            ->middleware(['throttle:account-actions', 'idempotency:required'])->name('top-ups.store');
        Route::get('top-ups/{payment}', [CustomerWalletController::class, 'topUpStatus'])
            ->whereUuid('payment')->name('top-ups.show');

        Route::post('cards/setup', [CustomerWalletController::class, 'cardSetup'])
            ->middleware('throttle:account-actions')->name('cards.setup');
        Route::delete('cards/{card}', [CustomerWalletController::class, 'removeCard'])
            ->whereUuid('card')->name('cards.destroy');

        Route::post('recipient', [CustomerWalletController::class, 'recipient'])
            ->middleware('throttle:account-actions')->name('recipient');
        // Step one texts a code to the sender; the code service limits how many.
        Route::post('transfers', [CustomerWalletController::class, 'prepareTransfer'])
            ->middleware(['throttle:account-actions', 'idempotency:required'])->name('transfers.store');
        Route::post('transfers/{transfer}/confirm', [CustomerWalletController::class, 'confirmTransfer'])
            ->whereUuid('transfer')->middleware(['throttle:account-actions', 'idempotency:required'])->name('transfers.confirm');
        Route::post('transfers/{transfer}/cancel', [CustomerWalletController::class, 'cancelTransfer'])
            ->whereUuid('transfer')->name('transfers.cancel');
    });

    Route::prefix('admin/wallet')->name('admin.wallet.')->middleware(['admin-network', 'admin-two-factor'])->group(function (): void {
        Route::get('settings', [AdminWalletController::class, 'settings'])->name('settings.show');
        Route::put('settings', [AdminWalletController::class, 'updateSettings'])->name('settings.update');
        Route::get('report', [AdminWalletController::class, 'report'])->name('report');
        Route::get('transfers', [AdminWalletController::class, 'transfers'])->name('transfers.index');
        Route::post('transfers/{transfer}/reverse', [AdminWalletController::class, 'reverse'])
            ->whereUuid('transfer')->middleware('idempotency')->name('transfers.reverse');
        Route::get('customers/{customer}', [AdminWalletController::class, 'customer'])
            ->whereUuid('customer')->name('customers.show');
        Route::post('customers/{customer}/adjustments', [AdminWalletController::class, 'adjust'])
            ->whereUuid('customer')->middleware(['throttle:account-actions', 'idempotency:required'])->name('customers.adjust');
    });
});
