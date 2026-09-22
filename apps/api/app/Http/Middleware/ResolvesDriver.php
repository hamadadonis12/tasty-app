<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domain\Shared\ErrorCode;
use App\Http\Api\V1\Support\ApiResponse;
use App\Models\Driver;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Binds the authenticated user's own driver record onto the request.
 *
 * Every driver endpoint works from this, and none of them accepts a driver id
 * from the caller. That is the whole reason it exists: if a driver could name
 * the driver they are acting as, every endpoint below would need to re-check
 * it, and one that forgot would be a way to read someone else's earnings.
 */
final class ResolvesDriver
{
    public function handle(Request $request, Closure $next): Response
    {
        $driver = Driver::where('user_id', $request->user()?->id)
            ->with(['user', 'activeVehicle', 'currentLocation'])
            ->first();

        if ($driver === null) {
            return ApiResponse::error(ErrorCode::Forbidden);
        }

        $request->attributes->set('driver', $driver);

        return $next($request);
    }
}
