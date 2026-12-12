<?php

declare(strict_types=1);

use App\Http\Api\V1\Admin\RestaurantKycController;
use App\Http\Api\V1\Owner\ComplianceController;
use Illuminate\Support\Facades\Route;

/*
 * Restaurant KYC, contract and payout account (close-out A5). Kept in its own
 * file, loaded from api.php.
 *
 * The owner's Compliance page, and the console's review queue, contract
 * versions and payout accounts to check. A restaurant goes live only once
 * its papers are approved, the contract in force is accepted and a payout
 * account is verified (the "compliance" step of the setup checklist).
 */
Route::middleware(['auth:sanctum', 'active'])->group(function (): void {
    Route::prefix('owner/restaurants/{restaurant}/compliance')->whereUuid('restaurant')->name('owner.restaurants.compliance.')->group(function (): void {
        Route::get('/', [ComplianceController::class, 'show'])->name('show');
        Route::post('documents', [ComplianceController::class, 'upload'])
            ->middleware('throttle:account-actions')->name('documents.store');
        Route::post('contract/accept', [ComplianceController::class, 'acceptContract'])
            ->middleware('throttle:account-actions')->name('contract.accept');
        Route::post('payout-account', [ComplianceController::class, 'storePayoutAccount'])
            ->middleware(['throttle:account-actions', 'idempotency'])->name('payout-account.store');
    });

    Route::prefix('admin/restaurant-kyc')->name('admin.restaurant-kyc.')->middleware(['admin-network', 'admin-two-factor'])->group(function (): void {
        Route::get('documents', [RestaurantKycController::class, 'documents'])->name('documents.index');
        Route::get('documents/{document}/file', [RestaurantKycController::class, 'document'])
            ->whereUuid('document')->name('documents.file');
        Route::post('documents/{document}/review', [RestaurantKycController::class, 'review'])
            ->whereUuid('document')->middleware('idempotency')->name('documents.review');

        Route::get('restaurants/{restaurant}', [RestaurantKycController::class, 'restaurant'])
            ->whereUuid('restaurant')->name('restaurants.show');

        Route::get('contracts', [RestaurantKycController::class, 'contracts'])->name('contracts.index');
        Route::post('contracts', [RestaurantKycController::class, 'storeContract'])
            ->middleware('idempotency')->name('contracts.store');
        Route::post('contracts/{contract}/publish', [RestaurantKycController::class, 'publishContract'])
            ->whereUuid('contract')->middleware('idempotency')->name('contracts.publish');

        Route::get('payout-accounts', [RestaurantKycController::class, 'payoutAccounts'])->name('payout-accounts.index');
        Route::get('payout-accounts/{account}', [RestaurantKycController::class, 'payoutAccount'])
            ->whereUuid('account')->name('payout-accounts.show');
        Route::post('payout-accounts/{account}/verify', [RestaurantKycController::class, 'verifyPayoutAccount'])
            ->whereUuid('account')->middleware('idempotency')->name('payout-accounts.verify');
        Route::post('payout-accounts/{account}/reject', [RestaurantKycController::class, 'rejectPayoutAccount'])
            ->whereUuid('account')->middleware('idempotency')->name('payout-accounts.reject');
    });
});
