<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Devices;

use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\DeviceToken;
use App\Models\Driver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Registering an app install for push notifications.
 *
 * Called by the app after sign-in and whenever the platform rotates the
 * token. Registering a token another account held moves it to this one: the
 * phone changed hands, and the previous owner must stop receiving the new
 * owner's notifications. Signing out unregisters it.
 */
final class DeviceController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'token' => ['required', 'string', 'max:4096'],
            'platform' => ['required', Rule::in(['ios', 'android', 'web'])],
            'app' => ['required', Rule::in(['customer', 'driver'])],
        ]);

        $user = $request->user();

        if ($validated['app'] === 'driver' && ! Driver::where('user_id', $user->id)->exists()) {
            throw DomainException::of(ErrorCode::Forbidden);
        }

        DeviceToken::updateOrCreate(['token' => $validated['token']], [
            'user_id' => $user->id,
            'platform' => $validated['platform'],
            'app' => $validated['app'],
            // Set by SetLocale from Accept-Language: notifications arrive in
            // the language the app was showing.
            'locale' => app()->getLocale(),
            'last_seen_at' => now(),
        ]);

        return ApiResponse::data(['registered' => true], status: 201);
    }

    public function destroy(Request $request): JsonResponse
    {
        $validated = $request->validate(['token' => ['required', 'string', 'max:4096']]);

        // Only the caller's own: unregistering someone else's phone would be a
        // way to silence their notifications.
        DeviceToken::where('token', $validated['token'])
            ->where('user_id', $request->user()->id)
            ->delete();

        return ApiResponse::noContent();
    }
}
