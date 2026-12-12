<?php

declare(strict_types=1);

use App\Http\Api\V1\Admin\TrustSafetyController;
use App\Http\Api\V1\Auth\SessionController;
use App\Http\Api\V1\Customer\StepUpController;
use App\Http\Api\V1\Integrity\IntegrityController;
use Illuminate\Support\Facades\Route;

/*
 * Trust and safety v2 (enterprise gaps B4). Kept in its own file, loaded
 * from api.php. The checks on sign-in, sign-up, code requests and checkout
 * are the RiskCheckpoint middleware on those routes in api.php.
 */

/*
 * App integrity checks (docs/security/app-integrity.md). Open before
 * sign-in, as the check is made at sign-in; limited per address.
 */
Route::prefix('integrity')->name('integrity.')->middleware('throttle:30,1')->group(function (): void {
    Route::post('challenge', [IntegrityController::class, 'challenge'])->name('challenge');
    Route::post('attest', [IntegrityController::class, 'attest'])->name('attest');
    Route::post('verify', [IntegrityController::class, 'verify'])->name('verify');
});

Route::middleware(['auth:sanctum', 'active'])->group(function (): void {
    // Signed-in devices, in the customer and the driver app.
    foreach (['customer', 'driver'] as $app) {
        Route::get("{$app}/sessions", [SessionController::class, 'index'])->name("{$app}.sessions.index");
        Route::middleware('throttle:account-actions')->group(function () use ($app): void {
            Route::delete("{$app}/sessions/{session}", [SessionController::class, 'destroy'])
                ->where('session', '[0-9]+')->name("{$app}.sessions.destroy");
            Route::post("{$app}/sessions/sign-out-others", [SessionController::class, 'signOutOthers'])
                ->name("{$app}.sessions.sign-out-others");
        });
    }

    // "Confirm it is you" before a checkout a risk rule questioned.
    Route::post('customer/step-up/request', [StepUpController::class, 'request'])
        ->middleware('throttle:otp-request')->name('customer.step-up.request');
    Route::post('customer/step-up/verify', [StepUpController::class, 'verify'])
        ->middleware('throttle:otp-verify')->name('customer.step-up.verify');

    // The risk page (admin console), behind the same checks as every admin route.
    Route::prefix('admin/risk')->name('admin.risk.')->middleware(['admin-network', 'admin-two-factor'])->group(function (): void {
        Route::get('rules', [TrustSafetyController::class, 'rules'])->name('rules.show');
        Route::put('rules', [TrustSafetyController::class, 'updateRules'])->name('rules.update');
        Route::get('decisions', [TrustSafetyController::class, 'decisions'])->name('decisions.index');
        Route::get('blocks', [TrustSafetyController::class, 'blocks'])->name('blocks.index');
        Route::post('flags/{flag}/block', [TrustSafetyController::class, 'blockFromFlag'])
            ->whereUuid('flag')->middleware('idempotency')->name('flags.block');
        Route::post('blocks/{block}/lift', [TrustSafetyController::class, 'lift'])
            ->whereUuid('block')->name('blocks.lift');
    });
});
