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
    private const MAX_DEVICES = 10;

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'token' => ['required', 'string', 'max:512'],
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

        /*
         * At most ten phones per account (audit NF-059): the oldest seen are
         * let go. One account could otherwise register any number of tokens.
         * Real push tokens are far under 512 characters; longer ones used to
         * break the database index and give a server error.
         */
        $keep = DeviceToken::where('user_id', $user->id)
            ->orderByDesc('last_seen_at')->orderByDesc('id')
            ->limit(self::MAX_DEVICES)->pluck('id');

        DeviceToken::where('user_id', $user->id)->whereNotIn('id', $keep)->delete();

        return ApiResponse::data(['registered' => true], status: 201);
    }

    public function destroy(Request $request): JsonResponse
    {
        $validated = $request->validate(['token' => ['required', 'string', 'max:512']]);

        // Only the caller's own: unregistering someone else's phone would be a
        // way to silence their notifications.
        DeviceToken::where('token', $validated['token'])
            ->where('user_id', $request->user()->id)
            ->delete();

        return ApiResponse::noContent();
    }
}
