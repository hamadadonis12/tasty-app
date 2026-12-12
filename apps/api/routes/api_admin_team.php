<?php

declare(strict_types=1);

use App\Http\Api\V1\Admin\TeamController as AdminTeamController;
use Illuminate\Support\Facades\Route;

/*
 * The console's Team page: administrators, their roles and cities, and the
 * roles themselves (tracker B1). Kept in its own file, loaded from api.php.
 * Inviting an administrator is POST admin/administrators; stopping one is
 * the accounts suspend endpoint.
 */
Route::middleware(['auth:sanctum', 'active'])->prefix('admin')->name('admin.')
    ->middleware(['admin-network', 'admin-two-factor'])->group(function (): void {
        Route::get('team', [AdminTeamController::class, 'members'])->name('team.members');
        Route::get('team/roles', [AdminTeamController::class, 'roles'])->name('team.roles');
        Route::middleware('throttle:account-actions')->group(function (): void {
            Route::post('team/roles', [AdminTeamController::class, 'storeRole'])
                ->middleware('idempotency')->name('team.roles.store');
            Route::patch('team/roles/{role}', [AdminTeamController::class, 'updateRole'])
                ->whereUuid('role')->name('team.roles.update');
            Route::delete('team/roles/{role}', [AdminTeamController::class, 'destroyRole'])
                ->whereUuid('role')->name('team.roles.destroy');
            Route::put('team/members/{user}/access', [AdminTeamController::class, 'updateAccess'])
                ->whereUuid('user')->name('team.members.access');
        });
    });
