<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Concerns;

use App\Domain\Accounts\Permission;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use Illuminate\Http\Request;

/**
 * The one permission check for the admin surface.
 *
 * It used to be copied into each admin controller, under two names and two
 * signatures. A check copied six times is a check that will one day differ in
 * one of them - the copies are where an "or is admin" shortcut gets added for
 * a deadline and never removed.
 */
trait RequiresPermission
{
    protected function requirePermission(Request $request, Permission $permission): void
    {
        if (! $request->user()?->hasPermissionTo($permission->value)) {
            throw DomainException::of(ErrorCode::Forbidden);
        }
    }

    /** At least one of these. For pages several roles share. */
    protected function requireAnyPermission(Request $request, Permission ...$permissions): void
    {
        foreach ($permissions as $permission) {
            if ($request->user()?->hasPermissionTo($permission->value)) {
                return;
            }
        }

        throw DomainException::of(ErrorCode::Forbidden);
    }
}
