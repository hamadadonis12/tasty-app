<?php

declare(strict_types=1);

use App\Http\Api\V1\Privacy\ConsentController;
use Illuminate\Support\Facades\Route;

/*
 * Privacy choices (close-out A6): what each person agrees to - marketing by
 * push, SMS or email, analytics, background location, personalised ads.
 * Kept in its own file, loaded from api.php. The same controller for the
 * customer app, the driver app and the restaurant portal; each route names
 * the kind of account it serves.
 */
Route::middleware(['auth:sanctum', 'active'])->group(function (): void {
    foreach (['customer', 'driver', 'owner'] as $subject) {
        Route::get("{$subject}/privacy/consents", [ConsentController::class, 'show'])
            ->defaults('subject', $subject)->name("{$subject}.privacy.consents.show");
        Route::put("{$subject}/privacy/consents", [ConsentController::class, 'update'])
            ->defaults('subject', $subject)->middleware('throttle:account-actions')->name("{$subject}.privacy.consents.update");
    }
});
