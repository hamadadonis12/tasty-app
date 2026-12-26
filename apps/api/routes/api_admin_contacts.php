<?php

declare(strict_types=1);

use App\Http\Api\V1\Admin\ContactRevealController as AdminContactRevealController;
use Illuminate\Support\Facades\Route;

/*
 * "Show number" on the console: a customer's or driver's full phone number,
 * for holders of admin.contact.reveal, each look audited. The pages show
 * them masked. Kept in its own file, loaded from api.php.
 */
Route::middleware(['auth:sanctum', 'active', 'admin-network', 'admin-two-factor', 'throttle:account-actions'])
    ->prefix('admin')->name('admin.')->group(function (): void {
        Route::post('orders/{order}/customer-phone', [AdminContactRevealController::class, 'orderCustomer'])
            ->whereUuid('order')->name('orders.customer-phone');
        Route::post('customers/{customer}/phone', [AdminContactRevealController::class, 'customer'])
            ->whereUuid('customer')->name('customers.phone');
        Route::post('drivers/{driver}/phone', [AdminContactRevealController::class, 'driver'])
            ->whereUuid('driver')->name('drivers.phone');
        Route::post('restaurants/{restaurant}/owner-phone', [AdminContactRevealController::class, 'restaurantOwner'])
            ->whereUuid('restaurant')->name('restaurants.owner-phone');
    });
