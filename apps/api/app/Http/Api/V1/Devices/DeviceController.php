<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Devices;

use App\Application\Devices\DeviceRegistry;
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
 * The phones a person uses, and their push tokens.
 *
 * The apps call this after sign-in, whenever Firebase or Huawei gives the
 * phone a new token, and on each launch. Each phone is identified by the
 * app's own install id and recorded with its system (ios, android, or huawei
 * for Huawei phones without Google services), model and versions; its push
 * token is optional, since a phone only has one once notifications are set
 * up and allowed.
 *
 * Older app versions send only {token, platform, app}; that still works and
 * is keyed by the token. A token another account held moves to this one: the
 * phone changed hands. Signing out unregisters it.
 */
final class DeviceController extends Controller
{
    private const MAX_DEVICES = DeviceRegistry::MAX_DEVICES;

    public function store(Request $request, DeviceRegistry $registry): JsonResponse
    {
        $request->validate(['app' => ['required', Rule::in(['customer', 'driver'])]]);
        $app = (string) $request->input('app');
        $user = $request->user();

        if ($app === 'driver' && ! Driver::where('user_id', $user->id)->exists()) {
            throw DomainException::of(ErrorCode::Forbidden);
        }

        if ($request->filled('install_id')) {
            $validated = $request->validate(DeviceRegistry::rules(''));

            // Locale from Accept-Language (SetLocale): notifications arrive in
            // the language the app was showing.
            $registry->record($user, $app, $validated, app()->getLocale());

            return ApiResponse::data(['registered' => true], status: 201);
        }

        $validated = $request->validate([
            'token' => ['required', 'string', 'max:512'],
            'platform' => ['required', Rule::in(['ios', 'android', 'huawei', 'web'])],
        ]);

        DeviceToken::updateOrCreate(['token' => $validated['token']], [
            'user_id' => $user->id,
            'platform' => $validated['platform'],
            'app' => $app,
            'push_service' => $validated['platform'] === 'huawei' ? 'hms' : 'fcm',
            'locale' => app()->getLocale(),
            'last_seen_at' => now(),
        ]);

        /*
         * At most ten phones per account and app (audit NF-059): the oldest
         * seen are let go. Real push tokens are far under 512 characters;
         * longer ones used to break the database index.
         */
        $keep = DeviceToken::where('user_id', $user->id)->where('app', $app)
            ->orderByDesc('last_seen_at')->orderByDesc('id')
            ->limit(self::MAX_DEVICES)->pluck('id');

        DeviceToken::where('user_id', $user->id)->where('app', $app)->whereNotIn('id', $keep)->delete();

        return ApiResponse::data(['registered' => true], status: 201);
    }

    public function destroy(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'install_id' => ['required_without:token', 'nullable', 'string', 'max:64'],
            'token' => ['required_without:install_id', 'nullable', 'string', 'max:512'],
        ]);

        // Only the caller's own: unregistering someone else's phone would be a
        // way to silence their notifications.
        $own = DeviceToken::where('user_id', $request->user()->id);

        if (! empty($validated['install_id'])) {
            // The phone stays on record; it just stops receiving this
            // account's notifications.
            (clone $own)->where('install_id', $validated['install_id'])->update(['token' => null, 'push_service' => null, 'voip_token' => null]);
        }

        if (! empty($validated['token'])) {
            (clone $own)->where('token', $validated['token'])->whereNull('install_id')->delete();
            (clone $own)->where('token', $validated['token'])->whereNotNull('install_id')->update(['token' => null, 'push_service' => null]);
        }

        return ApiResponse::noContent();
    }
}
