<?php

declare(strict_types=1);

use App\Http\Api\V1\Admin\FleetCashController as AdminFleetCashController;
use App\Http\Api\V1\Admin\FleetPartnerController as AdminFleetPartnerController;
use App\Http\Api\V1\Fleet\FleetAccountController;
use App\Http\Api\V1\Fleet\FleetCashController;
use App\Http\Api\V1\Fleet\FleetDeliveryController;
use App\Http\Api\V1\Fleet\FleetDriverActionController;
use App\Http\Api\V1\Fleet\FleetDriverController;
use App\Http\Api\V1\Fleet\FleetInviteController;
use App\Http\Api\V1\Fleet\FleetLiveController;
use App\Http\Api\V1\Fleet\FleetMoneyController;
use App\Http\Api\V1\Fleet\FleetPortalController;
use App\Http\Api\V1\Fleet\FleetShiftController;
use Illuminate\Support\Facades\Route;

/*
 * Fleet partners (docs/fleet/README.md): the fleet portal's endpoints, for
 * courier companies running their own drivers, and the admin console's
 * pages for managing them. Loaded from api.php.
 */

Route::middleware(['auth:sanctum', 'active'])->group(function (): void {
    // Everyone of the company: who am I, the side bar, Message TastyLife.
    Route::prefix('fleet')->name('fleet.')->middleware('fleet:any')->group(function (): void {
        Route::get('me', [FleetAccountController::class, 'me'])->name('me');
        Route::get('sidebar', [FleetPortalController::class, 'sidebar'])->name('sidebar');
        Route::get('support', [FleetPortalController::class, 'support'])->name('support.show');
        Route::post('support/messages', [FleetPortalController::class, 'writeSupport'])->middleware('throttle:account-actions')->name('support.write');

        // Cash a driver gave the company: anyone of the company may record it.
        Route::post('drivers/{driver}/cash-hand-ins', [FleetCashController::class, 'store'])
            ->whereUuid('driver')->middleware('idempotency:required')->name('drivers.cash');

        // Payouts, statements and cash: owners and accountants.
        Route::middleware('fleet:money')->group(function (): void {
            Route::get('money', FleetMoneyController::class)->name('money');
            Route::get('statements', [FleetPortalController::class, 'statements'])->name('statements.index');
            Route::get('statements/{week}', [FleetPortalController::class, 'statement'])->where('week', '\d{4}-\d{2}-\d{2}')->name('statements.show');
            Route::get('statements/{week}/download', [FleetPortalController::class, 'download'])->name('statements.download');
            Route::post('statements/{week}/disagree', [FleetPortalController::class, 'disagree'])->middleware('throttle:account-actions')->name('statements.disagree');
        });
    });

    Route::prefix('fleet')->name('fleet.')->middleware('fleet:ops')->group(function (): void {
        Route::get('live', [FleetLiveController::class, 'live'])->name('live');
        Route::get('deliveries/{delivery}', [FleetLiveController::class, 'delivery'])->whereUuid('delivery')->name('deliveries.show');
        Route::post('deliveries/{delivery}/release', [FleetDeliveryController::class, 'release'])
            ->whereUuid('delivery')->middleware(['idempotency', 'throttle:account-actions'])->name('deliveries.release');

        Route::get('drivers', [FleetDriverController::class, 'index'])->name('drivers.index');
        // Add a driver who has no app yet; they join when they sign up (portal redesign).
        Route::get('driver-invites', [FleetInviteController::class, 'index'])->name('driver-invites.index');
        Route::post('driver-invites', [FleetInviteController::class, 'store'])->middleware(['idempotency', 'throttle:account-actions'])->name('driver-invites.store');
        Route::post('driver-invites/{invite}/send', [FleetInviteController::class, 'send'])->whereUuid('invite')->middleware('throttle:account-actions')->name('driver-invites.send');
        Route::delete('driver-invites/{invite}', [FleetInviteController::class, 'destroy'])->whereUuid('invite')->name('driver-invites.destroy');
        Route::post('drivers/{driver}/documents', [FleetInviteController::class, 'document'])->whereUuid('driver')->middleware('throttle:account-actions')->name('drivers.documents.store');
        Route::post('drivers', [FleetDriverActionController::class, 'store'])->middleware(['idempotency', 'throttle:account-actions'])->name('drivers.store');
        Route::get('drivers/{driver}', [FleetDriverController::class, 'show'])->whereUuid('driver')->name('drivers.show');
        Route::post('drivers/{driver}/pause', [FleetDriverActionController::class, 'pause'])->whereUuid('driver')->name('drivers.pause');
        Route::post('drivers/{driver}/resume', [FleetDriverActionController::class, 'resume'])->whereUuid('driver')->name('drivers.resume');
        Route::post('drivers/{driver}/release', [FleetDriverActionController::class, 'release'])->whereUuid('driver')->name('drivers.release');
        Route::post('messages', [FleetDriverActionController::class, 'message'])->middleware(['idempotency', 'throttle:account-actions'])->name('messages.store');

        Route::get('shifts', [FleetShiftController::class, 'index'])->name('shifts.index');
        Route::post('shifts', [FleetShiftController::class, 'store'])->middleware('idempotency')->name('shifts.store');
        Route::delete('shifts/{shift}', [FleetShiftController::class, 'destroy'])->whereUuid('shift')->name('shifts.destroy');
        Route::put('shift-targets', [FleetShiftController::class, 'targets'])->name('shifts.targets');

        // The portal redesign (Dec 2026): side bar, search, week of shifts, requests, notes, support.
        Route::get('search', [FleetPortalController::class, 'search'])->middleware('throttle:60,1')->name('search');
        Route::get('shifts/week', [FleetPortalController::class, 'week'])->name('shifts.week');
        Route::post('shifts/copy-week', [FleetPortalController::class, 'copyWeek'])->middleware(['idempotency', 'throttle:account-actions'])->name('shifts.copy-week');
        Route::post('shift-requests/{shiftRequest}/decide', [FleetPortalController::class, 'decide'])->whereUuid('shiftRequest')->name('shift-requests.decide');
        Route::get('drivers/{driver}/detail', [FleetPortalController::class, 'driver'])->whereUuid('driver')->name('drivers.detail');
        Route::post('drivers/{driver}/notes', [FleetPortalController::class, 'addNote'])->whereUuid('driver')->middleware('throttle:account-actions')->name('drivers.notes.store');

        Route::middleware('fleet:owner')->group(function (): void {
            Route::get('members', [FleetAccountController::class, 'members'])->name('members.index');
            Route::post('members', [FleetAccountController::class, 'addMember'])->middleware('throttle:account-actions')->name('members.store');
            Route::delete('members/{member}', [FleetAccountController::class, 'removeMember'])->whereNumber('member')->name('members.destroy');
            Route::patch('members/{member}', [FleetAccountController::class, 'changeRole'])->whereNumber('member')->name('members.update');
        });
    });

    Route::prefix('admin')->name('admin.')->middleware(['admin-network', 'admin-two-factor'])->group(function (): void {
        Route::get('fleets', [AdminFleetPartnerController::class, 'index'])->name('fleets.index');
        Route::post('fleets', [AdminFleetPartnerController::class, 'store'])->middleware('idempotency')->name('fleets.store');
        Route::get('fleets/{fleet}', [AdminFleetPartnerController::class, 'show'])->whereUuid('fleet')->name('fleets.show');
        Route::patch('fleets/{fleet}', [AdminFleetPartnerController::class, 'update'])->whereUuid('fleet')->name('fleets.update');
        Route::post('fleets/{fleet}/suspend', [AdminFleetPartnerController::class, 'suspend'])->whereUuid('fleet')->name('fleets.suspend');
        Route::post('fleets/{fleet}/reactivate', [AdminFleetPartnerController::class, 'reactivate'])->whereUuid('fleet')->name('fleets.reactivate');
        Route::post('fleets/{fleet}/members', [AdminFleetPartnerController::class, 'addMember'])->whereUuid('fleet')->name('fleets.members.store');
        Route::delete('fleets/{fleet}/members/{member}', [AdminFleetPartnerController::class, 'removeMember'])
            ->whereUuid('fleet')->whereNumber('member')->name('fleets.members.destroy');
        Route::post('fleets/{fleet}/drivers', [AdminFleetPartnerController::class, 'assignDriver'])
            ->where('fleet', '[0-9a-fA-F-]{36}|tastylife')->name('fleets.drivers.assign');
        Route::get('fleets/{fleet}/cash', [AdminFleetCashController::class, 'show'])->whereUuid('fleet')->name('fleets.cash.show');
        Route::post('fleets/{fleet}/cash-hand-ins', [AdminFleetCashController::class, 'store'])
            ->whereUuid('fleet')->middleware('idempotency:required')->name('fleets.cash.store');
    });
});
