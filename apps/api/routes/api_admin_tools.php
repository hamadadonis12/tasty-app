<?php

declare(strict_types=1);

use App\Http\Api\V1\Admin\AccountController as AdminAccountController;
use App\Http\Api\V1\Admin\EmailLogController as AdminEmailLogController;
use App\Http\Api\V1\Admin\PricingController as AdminPricingController;
use Illuminate\Support\Facades\Route;

/*
 * Console tools added after the staging test report (13 Dec 2026). Kept in
 * their own file, loaded from api.php.
 */
Route::middleware(['auth:sanctum', 'active'])->prefix('admin')->name('admin.')
    ->middleware(['admin-network', 'admin-two-factor'])->group(function (): void {
        // What the platform emailed and whether it went (finding 1).
        Route::get('emails', [AdminEmailLogController::class, 'index'])->name('emails.index');

        // Send an invitation again (finding 2).
        Route::middleware('throttle:account-actions')->group(function (): void {
            Route::post('accounts/{user}/resend-invitation', [AdminAccountController::class, 'resendInvitation'])
                ->whereUuid('user')->name('accounts.resend-invitation');
            // Delete a switched-off delivery fee rule (S22).
            Route::delete('pricing/fee-rules/{rule}', [AdminPricingController::class, 'destroyRule'])
                ->whereUuid('rule')->name('pricing.fee-rules.destroy');
        });
    });
